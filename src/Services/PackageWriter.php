<?php

namespace BundlePackFlow\Services;

use Plenty\Modules\Order\Shipping\Package\Contracts\OrderShippingPackageRepositoryContract;
use Plenty\Modules\Order\Shipping\PackageType\Contracts\ShippingPackageTypeRepositoryContract;

class PackageWriter
{
    private $templates = null;

    public function apply(int $id, array $weights, $configured, bool $write): string
    {
        $repo = pluginApp(OrderShippingPackageRepositoryContract::class);
        $packages = $this->read($repo, $id);
        $target = count($weights);
        $summary = count($packages) . ' → ' . $target . ' Pakete (' . $this->describe($weights) . '). ';
        if (count($packages) > $target) {
            throw new \RuntimeException($summary . 'Überzählige Pakete bitte manuell prüfen. Nichts gelöscht.');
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
        $after = $this->read($repo, $id);
        if (count($after) !== $target) {
            throw new \RuntimeException('Kontrolllesung weicht ab. Erwartet ' . $target . ', gefunden ' . count($after) . '.');
        }
        foreach ($after as $p) {
            if (($expected[$p['id']] ?? -1) !== (int) ($p['weight'] ?? 0)) {
                throw new \RuntimeException('Paket-ID oder Gewicht nach dem Schreiben abweichend. Versand-Center prüfen.');
            }
        }
        return $summary . 'Gespeichert und geprüft.';
    }

    private function read(OrderShippingPackageRepositoryContract $repo, int $id): array
    {
        $data = $repo->getOrderShippingPackagesPaginated($id, ['items'], 1, 1000, 'id', 'asc');
        $rows = $data['entries'] ?? $data;
        if (!is_array($rows) || count($rows) > 500 || ($data['totalsCount'] ?? count($rows)) > count($rows)
            || ($data['lastPageNumber'] ?? 1) > 1 || (isset($data['isLastPage']) && !$data['isLastPage'])) {
            throw new \RuntimeException('Paketliste unvollständig oder zu lang.');
        }
        $result = [];
        foreach ($rows as $row) {
            $p = is_array($row) ? $row : $row->toArray();
            $key = (int) ($p['id'] ?? 0);
            if ($key < 1 || isset($result[$key]) || (int) ($p['orderId'] ?? 0) !== $id) {
                throw new \RuntimeException('Ungültige Paketdaten.');
            }
            foreach (['isClosed', 'packageNumber', 'labelPath', 'labelBase64', 'exportLabelBase64',
                'returnPackageNumber', 'palletId', 'packageSscc', 'mrn', 'atlasRegistration', 'items', 'extraWeight'] as $field) {
                if (!empty($p[$field])) {
                    throw new \RuntimeException('Paket ' . $key . ' ist geschützt (' . $field . '). Versand-Center prüfen.');
                }
            }
            $result[$key] = $p;
        }
        return $result;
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
