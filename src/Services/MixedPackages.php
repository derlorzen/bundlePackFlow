<?php

namespace BundlePackFlow\Services;

/** Map planned packages to physical quantities across multiple order lines. */
class MixedPackages
{
    public function plan(array $packages, array $plan, int $newTare, int $max): array
    {
        $contents = $this->contents($packages);
        $weights = $plan['weights'];
        $targets = array_fill(0, count($weights), []);
        foreach ($plan['groups'] as $group) {
            $parts = [];
            foreach ($group['rows'] as $row) {
                $vid = $this->positive($row['itemVariationId'] ?? null);
                $parts[$vid] = ($parts[$vid] ?? 0) + $this->positive($row['quantity'] ?? null);
            }
            // All zero-count lines share the last slot. Only the head determines the slots of a bundle.
            $count = $group['count'];
            $first = $count ? $group['first'] : count($weights) - 1;
            for ($i = $first; $i < $first + max(1, $count); $i++) {
                foreach ($parts as $vid => $total) {
                    $qty = $total;
                    if ($count > 1) {
                        $numerator = $total * $weights[$i];
                        if (!is_int($numerator) || $numerator % $group['grams'] !== 0) {
                            throw new \RuntimeException('Position ' . $group['id'] . ', Variante ' . $vid
                                . ' lässt sich nicht in ganzen Stückzahlen auf die Pakete aufteilen.');
                        }
                        $qty = (int) ($numerator / $group['grams']);
                    }
                    $targets[$i][$vid] = ($targets[$i][$vid] ?? 0) + $qty;
                }
            }
        }
        foreach ($targets as $i => $parts) {
            ksort($targets[$i]);
        }
        $this->checkTotals($contents['quantities'], $targets);
        $presets = [];
        $slots = $this->assign($contents['quantities'], $packages, $targets, $weights, $newTare, $max, $presets);
        $expected = [];
        $gross = [];
        foreach ($slots as $key => $i) {
            $expected[$key] = $targets[$i];
            $gross[$key] = $weights[$i] + ($packages[$key]['offset'] ?? $newTare) - ($presets[$key] ?? 0);
        }
        return ['before' => $contents, 'expected' => $expected, 'gross' => $gross,
            'operations' => $this->operations($contents, $expected), 'slots' => $slots, 'presets' => $presets];
    }

    private function checkTotals(array $actual, array $targets): void
    {
        $totals = [];
        foreach ($targets as $parts) {
            foreach ($parts as $vid => $qty) {
                $totals[$vid] = ($totals[$vid] ?? 0) + $qty;
            }
        }
        $found = [];
        foreach ($actual as $parts) {
            foreach ($parts as $vid => $qty) {
                $found[$vid] = ($found[$vid] ?? 0) + $qty;
            }
        }
        foreach ($totals + $found as $vid => $qty) {
            if (($found[$vid] ?? 0) !== ($totals[$vid] ?? 0)) {
                throw new \RuntimeException('Variante ' . $vid . ' hat ' . ($found[$vid] ?? 0) . ' von '
                    . ($totals[$vid] ?? 0) . ' Stück in den Paketen. Paketinhaltsliste prüfen.');
            }
        }
    }

    /** Prefer exact contents, then retain as many matching variants as possible. */
    private function assign(array $actual, array $packages, array $targets, array $weights, int $newTare, int $max, array &$presets): array
    {
        $slots = [];
        $offsets = [];
        $remaining = $weights;
        foreach ($actual as $key => $parts) {
            $offsets[$key] = $packages[$key]['offset'];
            if ($parts) {
                $i = array_search($parts, $targets, true);
                if ($i !== false) {
                    $slots[$key] = $i;
                    unset($targets[$i], $remaining[$i]);
                }
            }
        }
        $weightPlan = pluginApp(PackageWeight::class);
        foreach ($packages as $key => $p) {
            $i = $weightPlan->preset($p, $remaining);
            if ($i !== null) {
                $slots[$key] = $i;
                $presets[$key] = $p['extraWeight'];
                $offsets[$key] = $p['tare'];
                unset($targets[$i], $remaining[$i]);
            }
        }
        for ($key = -1; count($offsets) < count($weights); $key--) {
            $offsets[$key] = $newTare;
        }
        foreach ($offsets as $key => $offset) {
            if (isset($slots[$key])) {
                continue;
            }
            $best = null;
            $score = -1;
            foreach ($remaining as $i => $grams) {
                $match = count(array_intersect_key($targets[$i], $actual[$key] ?? []));
                if ($match > $score && $grams + $offset > 0 && $grams + $offset <= $max) {
                    $score = $match;
                    $best = $i;
                    if (empty($actual[$key])) {
                        break;
                    }
                }
            }
            if ($best === null) {
                // A valid assignment may need the smallest share for a parcel with extra weight.
                $free = array_diff_key($offsets, $presets);
                $available = $weights;
                foreach ($slots as $id => $assigned) {
                    if (isset($presets[$id])) {
                        unset($available[$assigned]);
                    } else {
                        unset($slots[$id]);
                    }
                }
                asort($free);
                arsort($available);
                $indices = array_keys($available);
                $n = 0;
                foreach ($free as $id => $value) {
                    $slots[$id] = $indices[$n++];
                }
                break;
            }
            $slots[$key] = $best;
            unset($remaining[$best]);
        }
        foreach ($slots as $key => $i) {
            $weightPlan->check($weights[$i], $offsets[$key], $max, $key > 0 ? 'Paket ' . $key : 'Neues Paket');
        }
        return $slots;
    }

    /** Each unmatched variation must have a single source. Never merge by deleting rows. */
    private function operations(array $contents, array $expected): array
    {
        $moves = [];
        $sources = $contents['rows'];
        $needed = [];
        foreach ($expected as $key => $parts) {
            foreach ($parts as $vid => $qty) {
                if (($contents['quantities'][$key][$vid] ?? 0) === $qty) {
                    unset($sources[$vid][$key]);
                } else {
                    $needed[$vid][$key] = $qty;
                }
            }
        }
        foreach ($needed as $vid => $destinations) {
            if (count($sources[$vid]) !== 1) {
                throw new \RuntimeException('Variante ' . $vid . ' in mehreren abweichenden Paketen. Zuordnung prüfen.');
            }
            $from = array_keys($sources[$vid])[0];
            $row = $sources[$vid][$from];
            $remaining = $contents['quantities'][$from][$vid];
            $last = isset($destinations[$from]) ? $from : array_keys($destinations)[0];
            $keep = $destinations[$last];
            unset($destinations[$last]);
            foreach ($destinations as $to => $qty) {
                $remaining -= $qty;
                $moves[] = ['row' => $row, 'from' => $from, 'to' => $to, 'qty' => $qty, 'left' => $remaining];
            }
            if ($keep !== $remaining) {
                throw new \RuntimeException('Mengenprüfung für Variante ' . $vid . ' fehlgeschlagen.');
            }
            if ($last !== $from) {
                $moves[] = ['row' => $row, 'from' => $from, 'to' => $last, 'qty' => $keep, 'left' => 0];
            }
        }
        return $moves;
    }

    public function contents(array $packages): array
    {
        $quantities = [];
        $rows = [];
        $articles = [];
        $ids = [];
        foreach ($packages as $key => $p) {
            if (!is_array($p['items'] ?? null)) {
                throw new \RuntimeException('Paketinhalt fehlt in Paket ' . $key . '.');
            }
            $quantities[$key] = [];
            foreach ($p['items'] as $row) {
                $row = is_object($row) ? $row->toArray() : $row;
                $id = $this->positive($row['id'] ?? null);
                $vid = $this->positive($row['variationId'] ?? null);
                $article = $this->positive($row['itemId'] ?? null);
                if (isset($ids[$id]) || isset($rows[$vid][$key]) || ($articles[$vid] ?? $article) !== $article
                    || (int) ($row['packageId'] ?? $key) !== $key) {
                    throw new \RuntimeException('Mehrdeutige Zuordnung von Variante ' . $vid . ' in Paket ' . $key . '.');
                }
                $ids[$id] = true;
                $articles[$vid] = $article;
                $quantities[$key][$vid] = $this->positive($row['itemQuantity'] ?? null);
                $rows[$vid][$key] = ['id' => $id, 'itemId' => $article, 'variationId' => $vid];
            }
            ksort($quantities[$key]);
        }
        ksort($quantities);
        ksort($articles);
        ksort($rows);
        foreach ($rows as $vid => $entries) {
            ksort($rows[$vid]);
        }
        return ['quantities' => $quantities, 'rows' => $rows, 'articles' => $articles];
    }

    private function positive($value): int
    {
        if (!is_numeric($value) || (int) $value < 1 || (float) $value !== (float) (int) $value) {
            throw new \RuntimeException('Paketinhalt im Mischauftrag benötigt eindeutige IDs und ganze positive Mengen.');
        }
        return (int) $value;
    }
}
