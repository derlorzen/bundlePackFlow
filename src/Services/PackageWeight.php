<?php

namespace BundlePackFlow\Services;

/** Order package weights are signed adjustments and gross weights, all in grams. */
class PackageWeight
{
    public function grams($value, string $field): int
    {
        if ($value === null || $value === false || $value === '') {
            return 0;
        }
        if (!is_numeric($value) || (float) $value !== (float) (int) $value) {
            throw new \RuntimeException($field . ' muss in ganzen Gramm vorliegen.');
        }
        return (int) $value;
    }

    public function measure(array $p, int $templateGrams): array
    {
        $key = $p['id'];
        $extra = $p['extraWeight'];
        $gross = $this->grams($p['weight'] ?? 0, 'Paketgewicht ' . $key);
        $items = $this->grams($p['itemsWeight'] ?? 0, 'Artikelgewicht ' . $key);
        $tare = $templateGrams;
        // An existing package may still use the packaging weight from an older template.
        if ($items > 0) {
            $tare = $gross - $items - $extra;
        }
        if ($items < 0 || $tare < 0) {
            throw new \RuntimeException('Paket ' . $key . ' hat widersprüchliche Gewichte. Gesamt ' . $gross
                . ' g, Artikel ' . $items . ' g, Anpassung ' . $extra . ' g.');
        }
        $p['tare'] = $tare;
        $p['offset'] = $tare + $extra;
        $p['goods'] = $gross - $p['offset'];
        return $p;
    }

    public function check(int $goods, int $offset, int $max, string $label): int
    {
        $gross = $goods + $offset;
        if ($gross < 1 || $gross > $max) {
            throw new \RuntimeException($label . ' ergibt ' . $gross . ' g aus ' . $goods
                . ' g Ware und ' . $offset . ' g Verpackung samt Anpassung. Zulässig sind 1 bis ' . $max . ' g.');
        }
        return $gross;
    }

    /** Keep the existing parcel's offset on its ID. Only reorder whole planned portions. */
    public function choose(array $portions, int $unit, array $source, int $max, int $newTare): int
    {
        $index = null;
        $required = null;
        foreach ($portions as $i => $qty) {
            $goods = $qty * $unit;
            $gross = $goods + $source['offset'];
            if ($index === null && $gross > 0 && $gross <= $max) {
                $index = $i;
            }
            if ($goods + $newTare > $max) {
                if ($required !== null || $gross < 1 || $gross > $max) {
                    $this->check($goods, $newTare, $max, 'Neues Paket');
                }
                $required = $i;
            }
        }
        if ($index === null) {
            $this->check($portions[0] * $unit, $source['offset'], $max,
                'Paket ' . $source['id'] . ' mit Anpassung ' . $source['extraWeight'] . ' g');
        }
        return $required ?? $index;
    }
}
