<?php

namespace App\Services\PropertyDuplicate;

final class PropertySimilarityScorer
{
    public function __construct(private AddressNormalizer $addresses) {}

    public function compare(array $a, array $b): array
    {
        $x = $this->addresses->parse($a['address'] ?? null);
        $y = $this->addresses->parse($b['address'] ?? null);
        $signals = [];
        $conflicts = [];
        foreach (['house' => 20, 'unit' => 30, 'block' => 0, 'section' => 0] as $field => $points) {
            if (! $x[$field] || ! $y[$field]) {
                continue;
            }
            if ($x[$field] === $y[$field]) {
                $signals[$field] = $points;
            } else {
                $conflicts[] = $field;
            }
        }
        foreach (['offer_type' => 0, 'type_id' => 0, 'location_id' => 0, 'rooms' => 10, 'total_area' => 15, 'floor' => 15, 'total_floors' => 5, 'residential_complex_id' => 0, 'residential_block_id' => 0, 'residential_section_id' => 0, 'residential_unit_id' => 30] as $field => $points) {
            if (empty($a[$field]) || empty($b[$field])) {
                continue;
            }
            $match = $field === 'total_area' ? abs((float) $a[$field] - (float) $b[$field]) <= 2 : $a[$field] == $b[$field];
            if ($match) {
                $signals[$field] = $points;
            } else {
                $conflicts[] = $field;
            }
        }
        $phone = static fn ($v) => preg_replace('/^992(?=\d{9}$)/', '', preg_replace('/\D/', '', $v ?? ''));
        $number = $phone($a['owner_phone'] ?? null);
        if (strlen($number) >= 9 && $number === $phone($b['owner_phone'] ?? null)) {
            $signals['phone'] = 20;
        }
        if (! empty($a['owner_client_id']) && $a['owner_client_id'] == ($b['owner_client_id'] ?? null)) {
            $signals['owner'] = 25;
        }
        if (isset($a['latitude'],$a['longitude'],$b['latitude'],$b['longitude']) && $a['latitude'] && $b['latitude'] && $a['longitude'] && $b['longitude']) {
            $meters = 111195 * hypot($a['latitude'] - $b['latitude'], ($a['longitude'] - $b['longitude']) * cos(deg2rad($a['latitude'])));
            if ($meters <= 100) {
                $signals['geo'] = 5;
            } elseif ($meters >= 2000) {
                $conflicts[] = 'geo';
            }
        }
        if (! empty($a['price']) && ! empty($b['price']) && ($a['currency'] ?? null) === ($b['currency'] ?? null) && abs(1 - $a['price'] / $b['price']) <= 0.05) {
            $signals['price'] = 3;
        }
        $words = static fn ($s) => array_unique(preg_split('/[^\pL\d]+/u', mb_strtolower($s ?? ''), -1, PREG_SPLIT_NO_EMPTY));
        $u = $words($a['description'] ?? '');
        $v = $words($b['description'] ?? '');
        if (count($u) >= 12 && count(array_intersect($u, $v)) / count(array_unique([...$u, ...$v])) >= 0.8) {
            $signals['description'] = 5;
        }
        $physical = isset($signals['rooms'],$signals['floor'],$signals['total_area'],$signals['type_id']);
        $identity = isset($signals['residential_unit_id']) || isset($signals['house'],$signals['unit']);
        $near = isset($signals['house']) || isset($signals['geo']);
        $owner = isset($signals['owner']) || isset($signals['phone']);
        $candidate = $identity || ($near && ($physical || $owner && isset($signals['total_area']))) ||
            (isset($signals['house'],$signals['rooms'],$signals['total_area'],$signals['total_floors']) && ! isset($signals['floor']));

        return compact('signals', 'conflicts', 'physical', 'identity', 'candidate', 'owner') + ['score' => array_sum($signals)];
    }
}
