<?php

namespace BundlePackFlow\Services;

use Plenty\Modules\Order\Shipping\Package\Contracts\OrderShippingPackageRepositoryContract;
use Plenty\Modules\Order\Shipping\Package\Contracts\OrderShippingPackageItemsRepositoryContract;
use Plenty\Modules\Order\Shipping\PackageType\Contracts\ShippingPackageTypeRepositoryContract;

class PackageWriter
{
    private $templates = null;

    public function apply(int $id, array $weights, $configured, bool $write, array $order, bool $split): string
    {
        $repo = pluginApp(OrderShippingPackageRepositoryContract::class);
        $packages = $this->read($repo, $id);
        $target = count($weights);
        $summary = count($packages) . ' → ' . $target . ' Pakete (' . $this->describe($weights) . '). ';
        if (count($packages) > $target) {
            throw new \RuntimeException($summary . 'Überzählige Pakete bitte manuell prüfen. Nichts gelöscht.');
        }

        foreach ($packages as $package) {
            if (!empty($package['items'])) {
                $service = pluginApp(PackedBundle::class);
                $plan = $service->plan($packages, $weights, $order);
                $summary .= $plan['summary'];
                if ($write && !$split) {
                    throw new \RuntimeException($summary . 'Zum Verteilen „Offene Paketinhalte aufteilen“ aktivieren.');
                }
                if ($plan['done']) {
                    return $summary . 'Mengen und Gewichte bereits passend.';
                }
                if (!$write) {
                    return $summary . 'Keine Änderung. Aufteilung ' . ($split ? 'aktiv.' : 'deaktiviert.');
                }
                return $summary . $this->distribute($repo, $service, $id, $packages, $plan, $configured);
            }
        }

        // Match by weight first to preserve correct packages even when their order differs.
        $remaining = [];
        foreach ($weights as $index => $grams) {
            $remaining[$grams][] = $index;
        }
        $mismatch = [];
        $existing = [];
        foreach ($packages as $package) {
            $grams = (int) ($package['weight'] ?? 0);
            if (!empty($remaining[$grams])) {
                $index = array_pop($remaining[$grams]);
                unset($weights[$index]);
            } else {
                $mismatch[] = $package;
            }
            if (($package['packageId'] ?? 0) > 0) {
                $existing[(int) $package['packageId']] = true;
            }
        }
        if (!$weights) {
            return $summary . 'Bereits passend.';
        }
        if (count($packages) > 1 && $mismatch) {
            throw new \RuntimeException($summary . 'Bestehende Mehrpaketsendung mit abweichenden Gewichten manuell prüfen.');
        }

        $planned = array_values($weights);
        $template = 0;
        if ($target > count($packages)) {
            try {
                $template = $this->resolveTemplate($configured, $existing);
            } catch (\Throwable $e) {
                throw new \RuntimeException($summary . $e->getMessage());
            }
        }
        if (!$write) {
            return $summary . ($template ? 'Versandpaket-ID ' . $template . '. ' : '') . 'Keine Änderung.';
        }

        // Each successful write is a subset of the target, so a retry can continue after a partial failure.
        $expected = [];
        foreach ($packages as $p) {
            $expected[(int) $p['id']] = (int) ($p['weight'] ?? 0);
        }
        $offset = 0;
        if ($mismatch) {
            $packageId = (int) $mismatch[0]['id'];
            $repo->updateOrderShippingPackage($packageId, ['weight' => $planned[0]]);
            $expected[$packageId] = $planned[0];
            $offset = 1;
        }
        for ($i = $offset; $i < count($planned); $i++) {
            $created = $repo->createOrderShippingPackage($id, [
                'packageId' => $template,
                'weight' => $planned[$i],
                'packageType' => 26
            ]);
            $newId = (int) ($created->id ?? 0);
            if ($newId < 1 || isset($expected[$newId])) {
                throw new \RuntimeException('Keine eindeutige Paket-ID nach dem Anlegen. Versand-Center prüfen.');
            }
            $expected[$newId] = $planned[$i];
        }
        try {
            $after = $this->read($repo, $id);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Kontrolllesung nach dem Schreiben fehlgeschlagen. ' . $e->getMessage());
        }
        if (count($after) !== $target) {
            throw new \RuntimeException('Kontrolllesung weicht ab. Erwartet ' . $target . ', gefunden ' . count($after) . '.');
        }
        foreach ($after as $p) {
            if (!empty($p['items'])) {
                throw new \RuntimeException('Unerwarteter Paketinhalt nach dem Schreiben. Versand-Center prüfen.');
            }
            if (($expected[$p['id']] ?? -1) !== (int) ($p['weight'] ?? 0)) {
                throw new \RuntimeException('Paket-ID oder Gewicht nach dem Schreiben abweichend. Versand-Center prüfen.');
            }
        }
        return $summary . 'Gespeichert und geprüft.';
    }

    private function distribute(OrderShippingPackageRepositoryContract $repo, PackedBundle $service, int $id,
        array $packages, array $plan, $configured): string
    {
        $items = pluginApp(OrderShippingPackageItemsRepositoryContract::class);
        $source = $plan['source'];
        $original = $plan['packed'][$source];
        $unit = $plan['unit'];
        $moves = $plan['moves'];
        $expected = $plan['expected'];
        $template = (int) ($packages[$source]['packageId'] ?? 0);
        if ($plan['new']) {
            $template = $this->resolveTemplate($configured, $template > 0 ? [$template => true] : []);
        }
        // Reserve empty destinations before touching the original package assignment.
        foreach ($plan['new'] as $quantity) {
            $created = $repo->createOrderShippingPackage($id, [
                'packageId' => $template, 'weight' => $quantity * $unit, 'packageType' => 26
            ]);
            $key = (int) ($created->id ?? 0);
            if ($key < 1 || isset($packages[$key]) || isset($moves[$key])) {
                throw new \RuntimeException('Neues Zielpaket ohne eindeutige ID. Quellmenge unverändert.');
            }
            $moves[$key] = $quantity;
        }
        $before = $this->read($repo, $id);
        if (count($before) !== count($expected) + count($moves)
            || array_diff_key($expected + $moves, $before)
            || $service->contents($before, $original['variationId']) !== $plan['packed']) {
            throw new \RuntimeException('Paketinhalt hat sich vor der Aufteilung geändert. Quellmenge unverändert.');
        }
        foreach ($moves as $key => $qty) {
            if ((int) ($before[$key]['weight'] ?? 0) !== $qty * $unit) {
                throw new \RuntimeException('Gewicht von Zielpaket ' . $key . ' weicht ab. Quellmenge unverändert.');
            }
        }
        $remaining = $original['itemQuantity'];
        try {
            // Release just the quantity for the next destination. Never delete packages or contents.
            foreach ($moves as $key => $qty) {
                $remaining -= $qty;
                $updated = $items->updateItemsInOrderShippingPackage($original['id'], ['itemQuantity' => $remaining]);
                if ((int) $updated !== 1) {
                    throw new \RuntimeException('Quellmenge nicht eindeutig aktualisiert.');
                }
                $items->createItemsForPackageOrder([[
                    'itemId' => $original['itemId'], 'variationId' => $original['variationId'], 'itemQuantity' => $qty
                ]], $key);
                $expected[$key] = $qty;
            }
            $after = $this->read($repo, $id);
            $this->verifyContents($service, $after, $original, $expected);
        } catch (\Throwable $e) {
            $status = $this->restoreMissing($repo, $service, $items, $id, $source, $original, $plan, $moves, $remaining);
            throw new \RuntimeException('Aufteilung bei Paket ' . $key . ' gestoppt. ' . $status . ' ' . $e->getMessage());
        }

        $changed = false;
        foreach ($expected as $key => $qty) {
            $grams = $qty * $unit;
            if ((int) ($after[$key]['weight'] ?? 0) !== $grams) {
                $repo->updateOrderShippingPackage($key, ['weight' => $grams]);
                $changed = true;
            }
        }
        if ($changed) {
            $after = $this->read($repo, $id);
            $this->verifyContents($service, $after, $original, $expected);
        }
        foreach ($expected as $key => $qty) {
            if ((int) ($after[$key]['weight'] ?? 0) !== $qty * $unit) {
                throw new \RuntimeException('Gewicht nach Aufteilung in Paket ' . $key . ' prüfen.');
            }
        }
        return 'Paketinhalte und Gewichte geprüft.';
    }

    private function verifyContents(PackedBundle $service, array $packages, array $original, array $expected): void
    {
        $actual = $service->contents($packages, $original['variationId']);
        if (count($packages) !== count($expected) || count($actual) !== count($expected)) {
            throw new \RuntimeException('Paketanzahl oder Belegung nach Aufteilung abweichend. Versand-Center prüfen.');
        }
        foreach ($expected as $key => $qty) {
            if (($actual[$key]['itemQuantity'] ?? null) !== $qty || $actual[$key]['itemId'] !== $original['itemId']) {
                throw new \RuntimeException('Inhaltsmenge oder Artikel in Paket ' . $key . ' abweichend. Versand-Center prüfen.');
            }
        }
    }

    // A timeout may happen after a successful insert. Never restore blindly or duplicate stock.
    private function restoreMissing($repo, PackedBundle $service, $items, int $id, int $source, array $original,
        array $plan, array $moves, int $remaining): string
    {
        $manual = 'Paketinhalte manuell prüfen.';
        try {
            $packages = $this->read($repo, $id);
            $actual = $service->contents($packages, $original['variationId']);
            $keys = $plan['expected'] + $moves;
            if (count($packages) !== count($keys) || array_diff_key($keys, $packages)
                || ($actual[$source]['id'] ?? null) !== $original['id']) {
                return $manual;
            }
            $needed = $original['itemQuantity'];
            foreach ($actual as $key => $row) {
                if ($row['itemId'] !== $original['itemId']) {
                    return $manual;
                }
                if (isset($moves[$key])) {
                    if ($row['itemQuantity'] !== $moves[$key]) {
                        return $manual;
                    }
                    $needed -= $row['itemQuantity'];
                }
            }
            foreach ($plan['packed'] as $key => $row) {
                if ($key !== $source && ($actual[$key] ?? null) !== $row) {
                    return $manual;
                }
            }
            if ($needed === $actual[$source]['itemQuantity']) {
                return 'Gesamtmenge vollständig. Pakete vor erneutem Lauf prüfen.';
            }
            if ($needed <= $actual[$source]['itemQuantity'] || $actual[$source]['itemQuantity'] !== $remaining) {
                return $manual;
            }
            $items->updateItemsInOrderShippingPackage($original['id'], ['itemQuantity' => $needed]);
            $check = $service->contents($this->read($repo, $id), $original['variationId']);
            $actual[$source]['itemQuantity'] = $needed;
            if ($check === $actual) {
                return 'Fehlmenge wieder dem Ursprungspaket zugeordnet. Pakete vor erneutem Lauf prüfen.';
            }
        } catch (\Throwable $ignored) {
            return $manual;
        }
        return $manual;
    }

    private function read(OrderShippingPackageRepositoryContract $repo, int $id): array
    {
        $result = [];
        $total = null;
        $last = null;
        for ($page = 1; $page <= 500; $page++) {
            $data = $repo->getOrderShippingPackagesPaginated($id, ['items'], $page, 1000, 'id', 'asc');
            // Plenty also returns a Laravel LengthAwarePaginator despite the documented array type.
            // Read only the page items and counters, without serializing URLs or pagination links.
            if (is_object($data)) {
                $wrapped = true;
                $rows = $data->items();
                $reported = $data->total();
                $end = $data->lastPage();
                $flag = !$data->hasMorePages();
                $pageNo = $data->currentPage();
            } elseif (is_array($data)) {
                $wrapped = array_key_exists('entries', $data) || array_key_exists('data', $data);
                $rows = $wrapped ? ($data['entries'] ?? $data['data'] ?? null) : $data;
                $reported = $data['totalsCount'] ?? $data['totalCount'] ?? $data['total'] ?? null;
                $end = $data['lastPageNumber'] ?? $data['last_page'] ?? null;
                $flag = $data['isLastPage'] ?? null;
                $pageNo = $data['page'] ?? $data['current_page'] ?? $page;
            } else {
                throw new \RuntimeException('Paketliste auf Seite ' . $page . ' hat kein lesbares Format.');
            }
            foreach ([$reported, $end, $pageNo] as $value) {
                if ($value !== null && (!is_numeric($value) || (int) $value < 0 || (float) $value !== (float) (int) $value)) {
                    throw new \RuntimeException('Ungültige Seitenangaben der Paketliste auf Seite ' . $page . '.');
                }
            }
            if ($reported !== null) {
                if ($total !== null && (int) $reported !== $total) {
                    throw new \RuntimeException('Paketanzahl hat sich beim Lesen geändert. Bitte erneut prüfen.');
                }
                $total = (int) $reported;
            }
            if ($end !== null) {
                if ($last !== null && (int) $end !== $last) {
                    throw new \RuntimeException('Seitenanzahl hat sich beim Lesen der Pakete geändert.');
                }
                $last = (int) $end;
            }
            if ($total > 500 || $last > 500) {
                throw new \RuntimeException('Paketliste überschreitet die Grenze von 500 Paketen.');
            }
            if (is_object($rows)) {
                $rows = $rows->toArray();
            }
            if ($rows === null && $total === 0) {
                $rows = [];
            }
            if (!is_array($rows) || ($page > 1 && !$wrapped)) {
                throw new \RuntimeException('Paketliste auf Seite ' . $page . ' hat kein lesbares Format.');
            }
            $hasNext = in_array($flag, [false, 0, '0', 'false'], true);
            $isLast = in_array($flag, [true, 1, '1', 'true'], true);
            if ($flag !== null && !$hasNext && !$isLast) {
                throw new \RuntimeException('Ungültiger Seitenstatus auf Seite ' . $page . '.');
            }
            $count = count($result) + count($rows);
            $detail = 'Seite ' . $page . ', gelesen ' . $count . ', gemeldet ' . ($total ?? '?')
                . ', letzte Seite ' . ($last ?? '?') . ', isLastPage=' . json_encode($flag) . '.';
            // Zero results can mean zero pages. A false last-page flag alone is not proof of missing records.
            if ($page === 1 && (int) $pageNo <= 1 && !$rows && ($last === null || $last <= 1)
                && ($total === 0 || ($last === 0 && $total === null))) {
                return [];
            }
            if ($count > 500 || (int) $pageNo !== $page || ($last !== null && $last < $page)
                || ($total !== null && $count > $total)) {
                throw new \RuntimeException('Widersprüchliche Paketliste. ' . $detail);
            }
            foreach ($rows as $row) {
                $p = is_object($row) ? $row->toArray() : $row;
                $key = (int) ($p['id'] ?? 0);
                if ($key < 1 || isset($result[$key]) || (int) ($p['orderId'] ?? 0) !== $id) {
                    throw new \RuntimeException('Paketdaten ungültig oder doppelt. ' . $detail);
                }
                if (is_object($p['items'] ?? null)) {
                    $p['items'] = $p['items']->toArray();
                }
                if (isset($p['items']['variationId'])) {
                    $p['items'] = [$p['items']];
                }
                foreach (['isClosed', 'packageNumber', 'labelPath', 'labelBase64', 'exportLabelBase64',
                    'returnPackageNumber', 'palletId', 'packageSscc', 'mrn', 'atlasRegistration', 'extraWeight'] as $field) {
                    if (!empty($p[$field])) {
                        throw new \RuntimeException('Paket ' . $key . ' ist geschützt (' . $field . '). Versand-Center prüfen.');
                    }
                }
                $result[$key] = $p;
            }

            $more = ($total !== null && $count < $total) || $last > $page;
            if ($page > 1 && !$rows) {
                throw new \RuntimeException('Leere Folgeseite der Paketliste. ' . $detail);
            }
            if (!$more && !$hasNext) {
                return $result;
            }
            if (!$rows || $isLast || $last === $page || $total === $count) {
                throw new \RuntimeException('Paketliste nicht eindeutig vollständig. ' . $detail);
            }
        }
        throw new \RuntimeException('Paketliste überschreitet die Abrufgrenze.');
    }

    private function resolveTemplate($configured, array $existing): int
    {
        if (!is_numeric($configured) || $configured < 0 || (float) $configured !== (float) (int) $configured) {
            throw new \RuntimeException('Versandpaket-ID muss eine ganze Zahl ab 0 sein.');
        }
        $id = (int) $configured;
        if (!$id && count($existing) === 1) {
            return array_keys($existing)[0];
        }
        if ($this->templates === null) {
            $types = pluginApp(ShippingPackageTypeRepositoryContract::class)->listShippingPackageTypes();
            $templates = [];
            foreach ($types as $model) {
                $type = is_array($model) ? $model : $model->toArray();
                if (($type['id'] ?? 0) > 0) {
                    $templates[(int) $type['id']] = true;
                }
            }
            $this->templates = $templates;
        }
        if (!$id && count($this->templates) === 1) {
            return array_keys($this->templates)[0];
        }
        if (!$id || !isset($this->templates[$id])) {
            throw new \RuntimeException('In der Plugin-Konfiguration eine gültige Versandpaket-ID hinterlegen.');
        }
        return $id;
    }

    private function describe(array $weights): string
    {
        $counts = [];
        foreach ($weights as $grams) {
            $counts[$grams] = ($counts[$grams] ?? 0) + 1;
        }
        $parts = [];
        foreach ($counts as $grams => $count) {
            $parts[] = $count . ' × ' . $grams . ' g';
        }
        return implode(', ', $parts);
    }
}
