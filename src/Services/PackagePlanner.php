<?php

namespace BundlePackFlow\Services;

use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;

class PackagePlanner
{
    /** Plan weights and retain the originating order lines for packed mixed orders. Cache lives for a single Flow invocation. */
    public function plan(array $order, $grams, $limit, array &$cache, string $singleBundleIds = ''): array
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
        if (!in_array((int) ($order['typeId'] ?? 0), [1, 2, 5], true) || !empty($order['hasDeliveryOrders'])) {
            throw new \RuntimeException('Nur Aufträge, Lieferaufträge und Gewährleistungen ohne untergeordnete Lieferaufträge zulässig.');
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
        $singleBundles = [];
        if (trim($singleBundleIds) !== '') {
            foreach (explode(',', $singleBundleIds) as $entry) {
                $entry = trim($entry);
                if ((int) $entry < 1 || (string) (int) $entry !== $entry) {
                    throw new \RuntimeException('Bei „Einzelversand für Bundle-Köpfe“ nur Varianten-IDs mit Komma trennen.');
                }
                $singleBundles[(int) $entry] = true;
            }
        }
        // Verify zero or missing head counts once per variation and Flow invocation.
        foreach (array_keys($heads) as $id) {
            $vid = (int) $lines[$id]['itemVariationId'];
            $reported = $cache[$vid]['packingUnits'] ?? null;
            if (empty($cache[$vid]['checked']) && ($reported === null || (is_numeric($reported) && (float) $reported === 0.0))) {
                $cache[$vid] = $this->checkHead($vid, $cache[$vid]);
            }
        }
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
        $poolDetails = [];
        $headDetails = [];
        foreach ($lines as $id => $item) {
            $vid = (int) $item['itemVariationId'];
            $v = $cache[$vid];
            $units = $this->integer($v['packingUnits'] ?? null, 'Packstück (Anzahl) der Variante ' . $vid, 0);
            $single = isset($heads[$id], $singleBundles[$vid]) && $units === 0
                && is_numeric($v['batchCount'] ?? null);
            if ($single) {
                $units = 1;
            }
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
            $detail = (isset($heads[$id]) ? 'Kopf ' : 'Variante ') . $vid . ' (' . $qty . ' × ' . $gross . ' g, '
                . 'Packstücke ' . $units;
            if (isset($heads[$id])) {
                if (!empty($v['checked'])) {
                    $detail .= ', Sammelabfrage ' . $v['batchCount'] . ', Einzelabfrage ' . $v['packingUnits'];
                }
                if ($single) {
                    $detail .= ', Einzelversand laut Konfiguration';
                }
                $headDetails[] = $detail . ')';
            }
            if ($mixed) {
                // A component contributes physical stock only through its parent.
                $groups[] = ['id' => $id, 'rows' => $children[$id] ?? [$item],
                    'grams' => $gross * $qty, 'first' => count($weights), 'count' => $units * $qty];
            }
            if ($units === 0) {
                $pooledIds[] = $id;
                $poolDetails[] = $detail . ')';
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
            $details = implode(', ', array_slice($poolDetails, 0, 5));
            if (count($poolDetails) > 5) {
                $details .= ' und ' . (count($poolDetails) - 5) . ' weitere Positionen';
            }
            if ($pooled > $max) {
                throw new \RuntimeException('Sammelpaket mit ' . $pooled . ' g überschreitet das Warenlimit von '
                    . $max . ' g. ' . $details . '.');
            }
            if (count($weights) >= $limit) {
                throw new \RuntimeException('Paketlimit ' . $limit . ' erreicht. Mit Sammelpaket wären es '
                    . (count($weights) + 1) . ' Pakete. ' . $details . '.');
            }
            $weights[] = $pooled;
        }
        return ['weights' => $weights, 'groups' => $groups, 'pooled' => $pooledIds,
            'heads' => implode(', ', array_slice($headDetails, 0, 5))];
    }

    private function checkHead(int $vid, array $batch): array
    {
        $model = pluginApp(VariationRepositoryContract::class)->findById($vid);
        $detail = is_object($model) ? $model->toArray() : $model;
        if ((int) ($detail['id'] ?? 0) !== $vid) {
            throw new \RuntimeException('Einzelabfrage für Bundle-Kopf ' . $vid . ' nicht eindeutig.');
        }
        $units = $this->integer($detail['packingUnits'] ?? null, 'Packstück (Anzahl) des Bundle-Kopfs ' . $vid, 0);
        return ['packingUnits' => $units, 'weightG' => $detail['weightG'] ?? $batch['weightG'],
            'checked' => true, 'batchCount' => $batch['packingUnits'] ?? 'fehlt'];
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
