<?php

namespace BundlePackFlow\Services;

/** Plan a split only for one fully assigned, homogeneous bundle component. */
class PackedBundle
{
    public function plan(array $packages, array $weights, array $order): array
    {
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
        foreach ($packages as $key => $p) {
            if (!isset($packed[$key])) {
                $empty[] = $key;
                continue;
            }
            $qty = $packed[$key]['itemQuantity'];
            $match = array_search($qty, $remaining, true);
            if ($match !== false && (int) ($p['weight'] ?? 0) === $qty * $unit) {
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
            return ['done' => true, 'summary' => $summary];
        }
        if ($source === null || count($remaining) < 2 || count($empty) >= count($remaining)) {
            throw new \RuntimeException($summary . 'Keine eindeutige Aufteilung der vorhandenen Pakete möglich.');
        }
        $remaining = array_values($remaining);
        $expected[$source] = array_shift($remaining);
        $moves = [];
        // Reuse only empty packages already sized for an outstanding target.
        foreach ($empty as $key) {
            $weight = (int) ($packages[$key]['weight'] ?? 0);
            $pos = $weight % $unit === 0 ? array_search((int) ($weight / $unit), $remaining, true) : false;
            if ($pos === false) {
                throw new \RuntimeException('Vorhandenes leeres Paket ' . $key . ' passt nicht zum Plan.');
            }
            $moves[$key] = $remaining[$pos];
            unset($remaining[$pos]);
        }
        if ($packed[$source]['itemQuantity'] !== $expected[$source] + array_sum($moves) + array_sum($remaining)) {
            throw new \RuntimeException('Mengenprüfung vor der Aufteilung fehlgeschlagen.');
        }
        return [
            'done' => false, 'summary' => $summary . 'Paket ' . $source . ' bleibt erhalten. ',
            'source' => $source, 'packed' => $packed, 'unit' => $unit, 'expected' => $expected,
            'moves' => $moves, 'new' => array_values($remaining)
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
