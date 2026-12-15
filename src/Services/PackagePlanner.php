<?php

namespace BundlePackFlow\Services;

use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;

class PackagePlanner
{
    /** Plan weights and retain the originating order lines for packed mixed orders. Cache lives for a single Flow invocation. */
    public function plan(array $order, $grams, $limit, array &$cache): array
    {
        if (empty($order['orderItems']) || !is_array($order['orderItems'])) {
            throw new \RuntimeException('Auftragspositionen fehlen.');
        }
        $items = $order['orderItems'];
        $hasBundle = false;
        foreach ($items as $item) {
            if (in_array((int) ($item['typeId'] ?? 0), [2, 3], true)) {
                $hasBundle = true;
                break;
            }
        }
        if (!$hasBundle) {
            return [];
        }
        if (!in_array((int) ($order['typeId'] ?? 0), [1, 2], true) || !empty($order['hasDeliveryOrders'])) {
            throw new \RuntimeException('Nur Kundenaufträge ohne Lieferaufträge oder eigenständige Lieferaufträge zulässig.');
        }
        foreach ($order['dates'] ?? [] as $date) {
            if (in_array((int) $date['typeId'], [1, 5], true) && !empty($date['date'])) {
                throw new \RuntimeException('Auftrag ist bereits abgeschlossen oder gelöscht.');
            }
        }
        $max = $this->integer($grams, 'Höchstgewicht', 1);
        $limit = $this->integer($limit, 'Paketlimit', 1);
        if ($limit > 500) {
            throw new \RuntimeException('Paketlimit darf höchstens 500 betragen.');
        }

        $mixed = false;
        $heads = [];
        $componentIds = [];
        $children = [];
        $lines = [];
        $needed = [];
        foreach ($items as $item) {
            $type = (int) ($item['typeId'] ?? 0);
            if (in_array($type, [4, 5, 6, 7, 8, 10, 12, 15], true)) {
                continue;
            }
            $id = $this->integer($item['id'] ?? null, 'Positions-ID', 1);
            if ($type === 3) {
                $links = [];
                foreach ($item['references'] ?? [] as $link) {
                    if (($link['referenceType'] ?? '') === 'bundle') {
                        if ((int) ($link['orderItemId'] ?? $id) !== $id) {
                            throw new \RuntimeException('Falsche Referenz an Position ' . $id);
                        }
                        $links[(int) ($link['referenceOrderItemId'] ?? 0)] = true;
                    }
                }
                if (count($links) !== 1) {
                    throw new \RuntimeException('Keine eindeutige Bundle-Referenz an Position ' . $id);
                }
                $head = array_keys($links)[0];
                $children[$head][] = $item;
                $componentIds[(int) ($item['itemVariationId'] ?? 0)] = true;
                continue;
            }
            if ($type !== 1 && $type !== 2) {
                throw new \RuntimeException('Position ' . $id . ' mit Typ ' . $type . ' bitte manuell prüfen.');
            }
            if (isset($lines[$id])) {
                throw new \RuntimeException('Doppelte Position ' . $id);
            }
            if ($type === 2) {
                $heads[$id] = true;
            } else {
                $mixed = true;
            }
            $variation = $this->integer($item['itemVariationId'] ?? null, 'Variante an Position ' . $id, 1);
            $needed[$variation] = true;
            $lines[$id] = $item;
        }
        if (array_diff_key($heads, $children) || array_diff_key($children, $heads)) {
            throw new \RuntimeException('Bundle-Kopf und Bestandteile sind nicht vollständig verknüpft.');
        }

        $mixed = $mixed || (count($heads) > 1 && count($componentIds) > 1);
        $this->loadVariations($needed, $cache);
        $fallback = [];
        foreach ($children as $id => $parts) {
            if (($cache[$lines[$id]['itemVariationId']]['weightG'] ?? 0) > 0) {
                continue;
            }
            foreach ($parts as $part) {
                $fallback[$this->integer($part['itemVariationId'] ?? null, 'Bestandteil-Variante', 1)] = true;
            }
        }
        $this->loadVariations($fallback, $cache);

        $weights = [];
        $groups = [];
        $pooled = 0;
        $pooledIds = [];
        foreach ($lines as $id => $item) {
            $vid = (int) $item['itemVariationId'];
            $v = $cache[$vid];
            $units = $this->integer($v['packingUnits'] ?? null, 'Packstück (Anzahl) der Variante ' . $vid, 0);
            $qty = $this->integer($item['quantity'] ?? null, 'Menge an Position ' . $id, 1);
            $gross = $v['weightG'] ?? 0;
            if ($gross <= 0 && isset($children[$id])) {
                // Component quantities on the order already cover all copies of the parent.
                $sum = 0;
                foreach ($children[$id] as $part) {
                    $partId = $part['itemVariationId'];
                    $partWeight = $this->integer($cache[$partId]['weightG'] ?? null, 'Gewicht der Variante ' . $partId, 1);
                    $amount = $part['quantity'] ?? null;
                    if (!is_numeric($amount) || $amount <= 0) {
                        throw new \RuntimeException('Ungültige Menge am Bestandteil ' . $partId);
                    }
                    $sum += $amount * $partWeight;
                }
                $gross = round($sum / $qty, 6);
            }
            $gross = $this->integer($gross, 'Bruttogewicht in g der Variante ' . $vid, 1);
            if ($mixed) {
                // A component contributes physical stock only through its parent.
                $groups[] = ['id' => $id, 'rows' => $children[$id] ?? [$item],
                    'grams' => $gross * $qty, 'first' => count($weights), 'count' => $units * $qty];
            }
            if ($units === 0) {
                $pooledIds[] = $id;
                $pooled += $gross * $qty;
                continue;
            }
            if ($units * $qty + count($weights) > $limit) {
                throw new \RuntimeException('Paketlimit überschritten. Packstückzahl und Bestellmenge prüfen.');
            }
            if ($gross > $units * $max || $gross < $units) {
                throw new \RuntimeException('Variante ' . $vid . ' mit ' . $gross . ' g passt nicht in ' . $units . ' Paket(e) zu maximal ' . $max . ' g.');
            }
            // Fill to the cap where feasible. Distribute evenly if that would leave empty parcels.
            for ($copy = 0; $copy < $qty; $copy++) {
                $left = $gross;
                $fill = $gross > ($units - 1) * $max;
                for ($n = $units; $n > 0; $n--) {
                    $weight = $fill ? min($max, $left) : (int) ceil($left / $n);
                    $weights[] = $weight;
                    $left -= $weight;
                }
            }
        }
        if ($pooled > 0) {
            if ($pooled > $max || count($weights) >= $limit) {
                throw new \RuntimeException('Sammelpaket überschreitet das Limit. Packstück (Anzahl) 0 an den Varianten prüfen.');
            }
            $weights[] = $pooled;
        }
        return ['weights' => $weights, 'groups' => $groups, 'pooled' => $pooledIds];
    }

    private function integer($value, string $field, int $min): int
    {
        if (!is_numeric($value) || (int) $value < $min || (float) $value !== (float) (int) $value) {
            throw new \RuntimeException($field . ' muss ganzzahlig und mindestens ' . $min . ' sein.');
        }
        return (int) $value;
    }

    private function loadVariations(array $needed, array &$cache): void
    {
        $ids = array_keys(array_diff_key($needed, $cache));
        if (!$ids) {
            return;
        }
        $repository = pluginApp(VariationRepositoryContract::class);
        foreach (array_chunk($ids, 100) as $batch) {
            foreach ($repository->showMultiple($batch, []) as $model) {
                $v = is_array($model) ? $model : $model->toArray();
                $id = (int) ($v['id'] ?? 0);
                if (isset($needed[$id])) {
                    $cache[$id] = ['packingUnits' => $v['packingUnits'] ?? null, 'weightG' => $v['weightG'] ?? null];
                }
            }
        }
        $missing = array_diff_key($needed, $cache);
        if ($missing) {
            throw new \RuntimeException('Varianten fehlen. IDs ' . implode(', ', array_keys($missing)));
        }
    }
}
