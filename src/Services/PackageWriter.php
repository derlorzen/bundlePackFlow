<?php

namespace BundlePackFlow\Services;

use Plenty\Modules\Order\Shipping\Package\Contracts\OrderShippingPackageRepositoryContract;
use Plenty\Modules\Order\Shipping\Package\Contracts\OrderShippingPackageItemsRepositoryContract;
use Plenty\Modules\Order\Shipping\PackageType\Contracts\ShippingPackageTypeRepositoryContract;

class PackageWriter
{
    private $templates = null;

    public function apply(int $id, array $plan, $configured, bool $write, array $order, bool $split, int $max): string
    {
        $repo = pluginApp(OrderShippingPackageRepositoryContract::class);
        $packages = $this->read($repo, $id);
        $weights = $plan['weights'];
        $target = count($weights);
        $summary = count($packages) . ' → ' . $target . ' Pakete (Ware ' . $this->describe($weights) . '). ';
        if ($plan['pooled']) {
            $summary .= '1 Sammelpaket für Positionen ' . implode(', ', $plan['pooled']) . '. ';
        }
        if (count($packages) > $target) {
            throw new \RuntimeException($summary . 'Überzählige Pakete bitte manuell prüfen. Nichts gelöscht.');
        }

        $weightPlan = pluginApp(PackageWeight::class);
        $existing = [];
        $this->loadTemplates();
        foreach ($packages as $key => $p) {
            $templateId = (int) ($p['packageId'] ?? 0);
            if ($templateId > 0) {
                $existing[$templateId] = true;
            }
            $packages[$key] = $weightPlan->measure($p, $this->tare($weightPlan, $templateId));
            if ($p['extraWeight'] || $packages[$key]['tare']) {
                $summary .= 'Paket ' . $key . ' mit ' . $packages[$key]['tare'] . ' g Verpackung und '
                    . $p['extraWeight'] . ' g Anpassung. ';
            }
        }
        try {
            $template = $target > count($packages) ? $this->resolveTemplate($configured, $existing) : 0;
        } catch (\Throwable $e) {
            throw new \RuntimeException($summary . $e->getMessage());
        }
        $newTare = $this->tare($weightPlan, $template);
        if ($newTare > 0) {
            $summary .= 'Neue Verpackung je ' . $newTare . ' g. ';
        }
        foreach ($packages as $package) {
            if (!empty($package['items'])) {
                if ($plan['groups']) {
                    return $summary . $this->distributeMixed($repo, $id, $packages, $plan, $template, $newTare, $max, $write, $split);
                }
                $service = pluginApp(PackedBundle::class);
                $plan = $service->plan($packages, $weights, $order, $max, $newTare);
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
                return $summary . $this->distribute($repo, $service, $id, $packages, $plan, $template, $newTare, $max);
            }
        }

        // Match by weight first to preserve correct packages even when their order differs.
        $remaining = [];
        foreach ($weights as $index => $grams) {
            $remaining[$grams][] = $index;
        }
        $mismatch = [];
        foreach ($packages as $package) {
            $grams = $package['goods'];
            // An empty package can store its manually set total entirely as an adjustment.
            // If that total already matches a planned parcel, keep the record unchanged.
            if ($grams === 0 && $package['extraWeight'] > 0 && isset($package['itemsWeight'])
                && (int) $package['itemsWeight'] === 0 && !empty($remaining[$package['extraWeight']])) {
                $grams = $package['extraWeight'];
                $package['offset'] = $package['tare'];
            }
            if (!empty($remaining[$grams])) {
                $weightPlan->check($grams, $package['offset'], $max, 'Paket ' . $package['id']);
                $index = array_pop($remaining[$grams]);
                unset($weights[$index]);
            } else {
                $mismatch[] = $package;
            }
        }
        if (!$weights) {
            return $summary . 'Bereits passend.';
        }
        if (count($packages) > 1 && $mismatch && (!$plan['groups'] || count($mismatch) > 1)) {
            throw new \RuntimeException($summary . 'Bestehende Mehrpaketsendung mit abweichenden Gewichten manuell prüfen.');
        }

        $planned = array_values($weights);
        $sourceGross = null;
        if ($mismatch) {
            $pos = $weightPlan->choose($planned, 1, $mismatch[0], $max, $newTare);
            $sourceGross = $planned[$pos] + $mismatch[0]['offset'];
            unset($planned[$pos]);
            $summary .= 'Paket ' . $mismatch[0]['id'] . ' erhält ' . $sourceGross . ' g gesamt. ';
        }
        foreach ($planned as $pos => $grams) {
            $planned[$pos] = $weightPlan->check($grams, $newTare, $max, 'Neues Paket');
        }
        if (!$write) {
            return $summary . ($template ? 'Versandpaket-ID ' . $template . '. ' : '') . 'Keine Änderung.';
        }

        // Each successful write is a subset of the target, so a retry can continue after a partial failure.
        $expected = [];
        foreach ($packages as $p) {
            $expected[(int) $p['id']] = (int) ($p['weight'] ?? 0);
        }
        if ($mismatch) {
            $packageId = (int) $mismatch[0]['id'];
            $repo->updateOrderShippingPackage($packageId, ['weight' => $sourceGross]);
            $expected[$packageId] = $sourceGross;
        }
        foreach ($planned as $grams) {
            $created = $repo->createOrderShippingPackage($id, [
                'packageId' => $template,
                'weight' => $grams,
                'packageType' => 26
            ]);
            $newId = (int) ($created->id ?? 0);
            if ($newId < 1 || isset($expected[$newId])) {
                throw new \RuntimeException('Keine eindeutige Paket-ID nach dem Anlegen. Versand-Center prüfen.');
            }
            $expected[$newId] = $grams;
        }
        try {
            $after = $this->read($repo, $id);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Kontrolllesung nach dem Schreiben fehlgeschlagen. ' . $e->getMessage());
        }
        $this->checkAdjustments($packages, $after);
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

    private function distributeMixed(OrderShippingPackageRepositoryContract $repo, int $id, array $packages,
        array $plan, int $template, int $newTare, int $max, bool $write, bool $split): string
    {
        $service = pluginApp(MixedPackages::class);
        $layout = $service->plan($packages, $plan, $newTare, $max);
        $summary = 'Mischauftrag. ' . count($layout['operations']) . ' Inhaltsänderungen. ';
        foreach ($layout['presets'] as $key => $grams) {
            $summary .= 'Paket ' . $key . ' mit Vorgabe von ' . $grams . ' g, vor dem Befüllen auf 0 g setzen. ';
        }
        if (!$write) {
            return $summary . 'Keine Änderung. Aufteilung ' . ($split ? 'aktiv.' : 'deaktiviert.');
        }
        if (!$split) {
            throw new \RuntimeException($summary . 'Zum Verteilen „Offene Paketinhalte aufteilen“ aktivieren.');
        }

        $ids = [];
        $expected = [];
        $gross = [];
        $before = $layout['before'];
        $ready = !$layout['operations'];
        foreach ($layout['slots'] as $slot => $index) {
            $key = $slot;
            if ($slot < 0) {
                $created = $repo->createOrderShippingPackage($id, ['packageId' => $template, 'packageType' => 26]);
                $key = (int) ($created->id ?? 0);
                if ($key < 1 || isset($packages[$key]) || isset($expected[$key])) {
                    throw new \RuntimeException('Neues Zielpaket ohne eindeutige ID. Quellmenge unverändert.');
                }
                $before['quantities'][$key] = [];
            }
            $ids[$slot] = $key;
            $expected[$key] = $layout['expected'][$slot];
            $gross[$key] = $layout['gross'][$slot];
            if (($packages[$key]['goods'] ?? null) !== $plan['weights'][$index]) {
                $ready = false;
            }
        }
        if ($ready) {
            return $summary . 'Mengen und Gewichte bereits passend.';
        }
        ksort($expected);
        ksort($before['quantities']);
        $fresh = $this->read($repo, $id);
        $this->checkAdjustments($packages, $fresh);
        if ($service->contents($fresh) !== $before) {
            throw new \RuntimeException('Paketinhalt vor Aufteilung geändert. Quellmenge unverändert.');
        }
        foreach ($fresh as $key => $p) {
            if (!isset($packages[$key])) {
                if ($p['extraWeight'] || (int) ($p['packageId'] ?? 0) !== $template) {
                    throw new \RuntimeException('Neues Paket ' . $key . ' hat abweichende Verpackung oder Anpassung.');
                }
                continue;
            }
            foreach (['weight', 'itemsWeight', 'packageId'] as $field) {
                if ((int) ($p[$field] ?? 0) !== (int) ($packages[$key][$field] ?? 0)) {
                    throw new \RuntimeException('Paket ' . $key . ' vor Aufteilung geändert (' . $field . ').');
                }
            }
        }

        if ($layout['presets']) {
            $fresh = $this->resetPresets($repo, $id, $fresh, $layout['presets']);
            if ($service->contents($fresh) !== $before) {
                throw new \RuntimeException('Paketinhalt beim Zurücksetzen geändert. Quellmenge unverändert.');
            }
        }
        $items = pluginApp(OrderShippingPackageItemsRepositoryContract::class);
        foreach ($layout['operations'] as $op) {
            $to = $ids[$op['to']];
            $row = $op['row'];
            $vid = $row['variationId'];
            if (!$op['left']) {
                // Relocate an intact row, preserving its identity and quantity.
                $updated = $items->updateItemsInOrderShippingPackage($row['id'], ['packageId' => $to]);
                if ((int) $updated !== 1) {
                    throw new \RuntimeException('Variante ' . $vid . ' nicht eindeutig nach Paket ' . $to . ' verschoben.');
                }
                continue;
            }
            try {
                $updated = $items->updateItemsInOrderShippingPackage($row['id'], ['itemQuantity' => $op['left']]);
                if ((int) $updated !== 1) {
                    throw new \RuntimeException('Quellmenge nicht eindeutig aktualisiert.');
                }
                $created = $items->createItemsForPackageOrder([[
                    'itemId' => $row['itemId'], 'variationId' => $vid, 'itemQuantity' => $op['qty']
                ]], $to);
                if (!$created) {
                    throw new \RuntimeException('Zielmenge nicht bestätigt.');
                }
            } catch (\Throwable $e) {
                $status = $this->restoreMixed($repo, $service, $items, $id, $fresh, $before, $op, $to);
                throw new \RuntimeException('Variante ' . $vid . ', Paket ' . $to . '. ' . $status . ' ' . $e->getMessage());
            }
        }

        $after = $this->read($repo, $id);
        $this->checkAdjustments($fresh, $after);
        $this->verifyMixed($service, $after, $expected, $before['articles']);
        $changed = false;
        foreach ($layout['slots'] as $slot => $index) {
            $key = $ids[$slot];
            $grams = $gross[$key];
            $goods = (int) ($after[$key]['itemsWeight'] ?? 0);
            if ($goods && $goods !== $plan['weights'][$index]) {
                throw new \RuntimeException('Paket ' . $key . ' hat ' . $goods . ' g Artikelgewicht statt '
                    . $plan['weights'][$index] . ' g. Varianten und Bundle-Gewichte prüfen.');
            }
            if ((int) ($after[$key]['weight'] ?? 0) !== $grams) {
                if ($goods) {
                    throw new \RuntimeException('Verpackungsgewicht von Paket ' . $key . ' prüfen.');
                }
                $repo->updateOrderShippingPackage($key, ['weight' => $grams]);
                $changed = true;
            }
        }
        if ($changed) {
            $after = $this->read($repo, $id);
            $this->checkAdjustments($fresh, $after);
            $this->verifyMixed($service, $after, $expected, $before['articles']);
            foreach ($gross as $key => $grams) {
                if ((int) ($after[$key]['weight'] ?? 0) !== $grams) {
                    throw new \RuntimeException('Gewicht in Paket ' . $key . ' prüfen.');
                }
            }
        }
        return $summary . 'Paketinhalte und Gewichte geprüft.';
    }

    private function verifyMixed(MixedPackages $service, array $packages, array $expected, array $articles): void
    {
        $result = $service->contents($packages);
        if ($result['quantities'] !== $expected || $result['articles'] !== $articles) {
            throw new \RuntimeException('Paketzuordnung im Mischauftrag abweichend. Versand-Center prüfen.');
        }
    }

    private function restoreMixed($repo, MixedPackages $service, $items, int $id, array $fresh,
        array $before, array $op, int $to): string
    {
        $manual = 'Paketinhalte vor erneutem Lauf prüfen.';
        try {
            $row = $op['row'];
            $vid = $row['variationId'];
            $from = $op['from'];
            $packages = $this->read($repo, $id);
            $this->checkAdjustments($fresh, $packages);
            $now = $service->contents($packages);
            if (array_keys($now['quantities']) !== array_keys($before['quantities'])
                || ($now['rows'][$vid][$from] ?? null) !== $row || isset($now['rows'][$vid][$to])
                || $now['quantities'][$from][$vid] !== $op['left']) {
                return $manual;
            }
            $missing = 0;
            foreach ($before['quantities'] as $key => $parts) {
                $missing += ($parts[$vid] ?? 0) - ($now['quantities'][$key][$vid] ?? 0);
            }
            if ($missing !== $op['qty']) {
                return $manual;
            }
            $now['quantities'][$from][$vid] += $missing;
            $items->updateItemsInOrderShippingPackage($row['id'], ['itemQuantity' => $op['left'] + $missing]);
            if ($service->contents($this->read($repo, $id)) === $now) {
                return 'Fehlmenge wieder dem Ursprungspaket zugeordnet. ' . $manual;
            }
        } catch (\Throwable $ignored) {
            return $manual;
        }
        return $manual;
    }

    private function distribute(OrderShippingPackageRepositoryContract $repo, PackedBundle $service, int $id,
        array $packages, array $plan, int $template, int $newTare, int $max): string
    {
        $items = pluginApp(OrderShippingPackageItemsRepositoryContract::class);
        $source = $plan['source'];
        $original = $plan['packed'][$source];
        $unit = $plan['unit'];
        $moves = $plan['moves'];
        $expected = $plan['expected'];
        $offsets = [];
        foreach ($packages as $key => $package) {
            $offsets[$key] = $package['offset'];
        }
        // Reserve empty destinations before touching the original package assignment.
        foreach ($plan['new'] as $quantity) {
            $created = $repo->createOrderShippingPackage($id, [
                'packageId' => $template, 'packageType' => 26
            ]);
            $key = (int) ($created->id ?? 0);
            if ($key < 1 || isset($packages[$key]) || isset($moves[$key])) {
                throw new \RuntimeException('Neues Zielpaket ohne eindeutige ID. Quellmenge unverändert.');
            }
            $moves[$key] = $quantity;
            $offsets[$key] = $newTare;
        }
        $before = $this->read($repo, $id);
        $this->checkAdjustments($packages, $before);
        $this->verifyBeforeSplit($service, $before, $plan, $moves, $original['variationId']);
        $weightPlan = pluginApp(PackageWeight::class);
        foreach ($moves as $key => $qty) {
            if (!isset($packages[$key])) {
                $offsets[$key] += $before[$key]['extraWeight'];
            } else {
                foreach (['weight', 'itemsWeight', 'packageId'] as $field) {
                    if ((int) ($packages[$key][$field] ?? 0) !== (int) ($before[$key][$field] ?? 0)) {
                        throw new \RuntimeException('Paket ' . $key . ' wurde vor der Aufteilung geändert (' . $field . ').');
                    }
                }
                $offsets[$key] -= $plan['presets'][$key] ?? 0;
            }
            $weightPlan->check($qty * $unit, $offsets[$key], $max, 'Zielpaket ' . $key);
        }
        if ($plan['presets']) {
            $confirmed = $this->resetPresets($repo, $id, $before, $plan['presets']);
            $this->verifyBeforeSplit($service, $confirmed, $plan, $moves, $original['variationId']);
            $before = $confirmed;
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

        $this->checkAdjustments($before, $after);
        $changed = false;
        foreach ($expected as $key => $qty) {
            $grams = $qty * $unit + $offsets[$key];
            if ((int) ($after[$key]['weight'] ?? 0) !== $grams) {
                if ((int) ($after[$key]['itemsWeight'] ?? 0) === $qty * $unit) {
                    throw new \RuntimeException('Paket ' . $key . ' hat nach der Aufteilung ' . $after[$key]['weight']
                        . ' g statt ' . $grams . ' g. Verpackungsgewicht prüfen.');
                }
                $repo->updateOrderShippingPackage($key, ['weight' => $grams]);
                $changed = true;
            }
        }
        if ($changed) {
            $after = $this->read($repo, $id);
            $this->checkAdjustments($before, $after);
            $this->verifyContents($service, $after, $original, $expected);
        }
        foreach ($expected as $key => $qty) {
            if ((int) ($after[$key]['weight'] ?? 0) !== $qty * $unit + $offsets[$key]) {
                throw new \RuntimeException('Gewicht nach Aufteilung in Paket ' . $key . ' prüfen.');
            }
        }
        return 'Paketinhalte und Gewichte geprüft.';
    }

    private function resetPresets(OrderShippingPackageRepositoryContract $repo, int $id, array $before, array $presets): array
    {
        // Clear only the planned, rechecked adjustment. Read back once for the whole batch.
        foreach (array_keys($presets) as $key) {
            $repo->updateOrderShippingPackage($key, ['extraWeight' => 0]);
            $before[$key]['extraWeight'] = 0;
        }
        $confirmed = $this->read($repo, $id);
        foreach ($presets as $key => $grams) {
            if (($confirmed[$key]['extraWeight'] ?? null) !== 0) {
                throw new \RuntimeException('Paket ' . $key . ' hatte eine Vorgabe von ' . $grams
                    . ' g. Zurücksetzen auf 0 g nicht bestätigt. Quellmenge unverändert.');
            }
        }
        $this->checkAdjustments($before, $confirmed);
        return $confirmed;
    }

    private function verifyBeforeSplit(PackedBundle $service, array $before, array $plan, array $moves, int $variation): void
    {
        $expected = $plan['expected'];
        if (count($before) !== count($expected) + count($moves)
            || array_diff_key($expected + $moves, $before)
            || $service->contents($before, $variation) !== $plan['packed']) {
            throw new \RuntimeException('Paketinhalt hat sich vor der Aufteilung geändert. Quellmenge unverändert.');
        }
    }

    private function checkAdjustments(array $before, array $after): void
    {
        foreach ($before as $id => $p) {
            if (!isset($after[$id]) || $p['extraWeight'] !== $after[$id]['extraWeight']) {
                throw new \RuntimeException('Paket ' . $id . ' fehlt oder die Gewichtsanpassung hat sich geändert. Vorher '
                    . $p['extraWeight'] . ' g, jetzt ' . ($after[$id]['extraWeight'] ?? '?') . ' g. Versand-Center prüfen.');
            }
        }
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
        $weightPlan = pluginApp(PackageWeight::class);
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
                    'returnPackageNumber', 'palletId', 'packageSscc', 'mrn', 'atlasRegistration'] as $field) {
                    if (!empty($p[$field])) {
                        throw new \RuntimeException('Paket ' . $key . ' ist geschützt (' . $field . '). Versand-Center prüfen.');
                    }
                }
                $p['extraWeight'] = $weightPlan->grams($p['extraWeight'] ?? 0, 'Anpassung von Paket ' . $key);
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

    private function tare(PackageWeight $weightPlan, int $template): int
    {
        $grams = $weightPlan->grams($this->templates[$template] ?? 0, 'Verpackungsgewicht der Vorlage ' . $template);
        if ($grams < 0) {
            throw new \RuntimeException('Negatives Verpackungsgewicht der Vorlage ' . $template . '.');
        }
        return $grams;
    }

    private function loadTemplates(): void
    {
        if ($this->templates === null) {
            $types = pluginApp(ShippingPackageTypeRepositoryContract::class)->listShippingPackageTypes();
            $templates = [];
            foreach ($types as $model) {
                $type = is_array($model) ? $model : $model->toArray();
                if (($type['id'] ?? 0) > 0) {
                    $templates[(int) $type['id']] = $type['individualWeight'] ?? 0;
                }
            }
            $this->templates = $templates;
        }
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
