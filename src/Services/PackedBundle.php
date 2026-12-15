<?php

namespace BundlePackFlow\Services;

/** Plan a split only for one fully assigned, homogeneous bundle component. */
class PackedBundle
{
    public function plan(array $packages, array $weights, array $order, int $max, int $newTare): array
    {
        $weightPlan = pluginApp(PackageWeight::class);
        $variation = 0;
        $total = 0;
        foreach ($order['orderItems'] ?? [] as $line) {
            $type = (int) $line['typeId'];
            if ($type === 1) {
                throw new \RuntimeException('Paketinhalt bei Mischaufträgen mit Einzelartikeln manuell prüfen.');
            }
            if ($type !== 3) {
                continue;
            }
            $vid = $this->positive($line['itemVariationId'] ?? null, 'Bestandteil-Variante');
            if ($variation && $vid !== $variation) {
                throw new \RuntimeException('Verschiedene Paketbestandteile. Keine automatische Aufteilung.');
            }
            $variation = $vid;
            $total += $this->positive($line['quantity'] ?? null, 'Bestandteilmenge');
        }
        $grams = array_sum($weights);
        if (!$total || !$grams || $grams % $total !== 0) {
            throw new \RuntimeException('Gewicht pro Bestandteil nicht eindeutig. Mengen und Bruttogewichte prüfen.');
        }
        $unit = (int) ($grams / $total);
        $targets = [];
        foreach ($weights as $weight) {
            if ($weight % $unit !== 0) {
                throw new \RuntimeException('Paket mit ' . $weight . ' g würde einen Bestandteil teilen.');
            }
            $targets[] = (int) ($weight / $unit);
        }

        $packed = $this->contents($packages, $variation);
        $quantities = array_column($packed, 'itemQuantity');
        $assigned = array_sum($quantities);
        if ($assigned !== $total) {
            throw new \RuntimeException('Variante ' . $variation . ' hat ' . $assigned . ' von ' . $total
                . ' Stück in den Paketen. Nur vollständig zugeordnete Mengen aufteilen.');
        }
        $remaining = $targets;
        $expected = [];
        $empty = [];
        $source = null;
        $unweighed = false;
        foreach ($packages as $key => $p) {
            if (!isset($packed[$key])) {
                $empty[] = $key;
                continue;
            }
            $qty = $packed[$key]['itemQuantity'];
            $match = array_search($qty, $remaining, true);
            if ($match !== false && ($p['goods'] === $qty * $unit || $p['goods'] === 0)) {
                $unweighed = $unweighed || $p['goods'] === 0;
                $weightPlan->check($qty * $unit, $p['offset'], $max, 'Paket ' . $key);
                unset($remaining[$match]);
                $expected[$key] = $qty;
            } elseif ($source === null) {
                $source = $key;
            } else {
                throw new \RuntimeException('Mehrere befüllte Pakete weichen vom Plan ab. Bitte manuell prüfen.');
            }
        }
        $summary = 'Variante ' . $variation . ', ' . $total . ' Stück, Zielmengen ' . implode(' + ', $targets) . '. ';
        if (!$remaining && !$empty && $source === null) {
            if ($unweighed) {
                throw new \RuntimeException('Pakete vollständig befüllt, aber Gewicht fehlt. Versand-Center prüfen.');
            }
            return ['done' => true, 'summary' => $summary];
        }
        if ($source === null || count($remaining) < 2 || count($empty) >= count($remaining)) {
            throw new \RuntimeException($summary . 'Keine eindeutige Aufteilung der vorhandenen Pakete möglich.');
        }
        $moves = [];
        $presets = [];
        $offsets = [$source => $packages[$source]['offset']];
        foreach ($empty as $key) {
            $p = $packages[$key];
            // 1.1.0 reserved destinations with the planned weight before adding any items.
            // Only a full matching preset may be replaced by the actual contents.
            if ($p['extraWeight'] > 0 && $p['goods'] === 0 && (int) ($p['itemsWeight'] ?? 0) === 0) {
                foreach ([(int) $p['weight'], $p['extraWeight']] as $grams) {
                    if ($grams % $unit !== 0) {
                        continue;
                    }
                    $pos = array_search((int) ($grams / $unit), $remaining, true);
                    if ($pos !== false) {
                        $weightPlan->check($grams, $p['tare'], $max, 'Zielpaket ' . $key);
                        $presets[$key] = $p['extraWeight'];
                        $moves[$key] = $remaining[$pos];
                        unset($remaining[$pos]);
                        continue 2;
                    }
                }
            }
            // An empty parcel's starting weight does not determine its capacity.
            $offsets[$key] = $p['offset'];
        }

        // Negative keys represent missing parcels. Pair heavier portions with the
        // smaller offsets only if the original order would break a weight limit.
        for ($i = count($offsets); $i < count($remaining); $i++) {
            $offsets[-$i] = $newTare;
        }
        $remaining = array_values($remaining);
        $i = 0;
        foreach ($offsets as $offset) {
            $gross = $remaining[$i++] * $unit + $offset;
            if ($gross < 1 || $gross > $max) {
                asort($offsets);
                rsort($remaining);
                break;
            }
        }
        $new = [];
        $i = 0;
        foreach ($offsets as $key => $offset) {
            $qty = $remaining[$i++];
            $label = 'Neues Paket';
            if ($key > 0) {
                $p = $packages[$key];
                $label = 'Paket ' . $key . ' (bisher ' . ($p['weight'] ?? 0) . ' g gesamt, '
                    . ($p['itemsWeight'] ?? 0) . ' g Artikel, ' . $p['extraWeight'] . ' g Anpassung)';
            }
            $weightPlan->check($qty * $unit, $offset, $max, $label);
            if ($key === $source) {
                $expected[$key] = $qty;
            } elseif ($key < 0) {
                $new[] = $qty;
            } else {
                $moves[$key] = $qty;
            }
        }
        if ($packed[$source]['itemQuantity'] !== $expected[$source] + array_sum($moves) + array_sum($new)) {
            throw new \RuntimeException('Mengenprüfung vor der Aufteilung fehlgeschlagen.');
        }
        foreach ($moves as $key => $qty) {
            $p = $packages[$key];
            $gross = $qty * $unit + $p['offset'] - ($presets[$key] ?? 0);
            $summary .= 'Leeres Paket ' . $key . ' (bisher ' . ($p['weight'] ?? 0) . ' g) erhält '
                . $qty . ' Stück mit ' . $gross . ' g gesamt. ';
            if (isset($presets[$key])) {
                $summary .= 'Vorgabe von ' . $presets[$key] . ' g wird vor dem Befüllen auf 0 g gesetzt. ';
            }
        }
        return [
            'done' => false, 'summary' => $summary . 'Paket ' . $source . ' behält ' . $expected[$source] . ' Stück mit ' . ($expected[$source] * $unit + $packages[$source]['offset']) . ' g gesamt. ',
            'source' => $source, 'packed' => $packed, 'unit' => $unit, 'expected' => $expected,
            'moves' => $moves, 'new' => $new, 'presets' => $presets
        ];
    }

    /** Normalize package-item rows and verify their identity, not just the total weight. */
    public function contents(array $packages, int $variation): array
    {
        $packed = [];
        $ids = [];
        $item = null;
        foreach ($packages as $key => $package) {
            if (!array_key_exists('items', $package) || !is_array($package['items'])) {
                throw new \RuntimeException('Inhalt von Paket ' . $key . ' konnte nicht vollständig gelesen werden.');
            }
            $rows = $package['items'];
            if (!$rows) {
                continue;
            }
            if (count($rows) !== 1) {
                throw new \RuntimeException('Paket ' . $key . ' hat ' . count($rows) . ' Inhaltspositionen. Bitte manuell prüfen.');
            }
            $row = array_values($rows)[0];
            $row = is_object($row) ? $row->toArray() : $row;
            $id = $this->positive($row['id'] ?? null, 'Inhalts-ID in Paket ' . $key);
            $itemId = $this->positive($row['itemId'] ?? null, 'Artikel-ID in Paket ' . $key);
            $vid = $this->positive($row['variationId'] ?? null, 'Varianten-ID in Paket ' . $key);
            if ($vid !== $variation || ($item !== null && $item !== $itemId)
                || isset($ids[$id]) || (int) ($row['packageId'] ?? $key) !== $key) {
                throw new \RuntimeException('Paket ' . $key . ' mit Variante ' . $vid
                    . ' ist dem Bestandteil ' . $variation . ' nicht eindeutig zugeordnet.');
            }
            $ids[$id] = true;
            $item = $itemId;
            $packed[$key] = ['id' => $id, 'itemId' => $itemId, 'variationId' => $vid,
                'itemQuantity' => $this->positive($row['itemQuantity'] ?? null, 'Paketmenge in Paket ' . $key)];
        }
        ksort($packed);
        return $packed;
    }

    private function positive($value, string $field): int
    {
        if (!is_numeric($value) || (int) $value < 1 || (float) $value !== (float) (int) $value) {
            throw new \RuntimeException($field . ' fehlt oder ist keine positive ganze Zahl.');
        }
        return (int) $value;
    }
}
