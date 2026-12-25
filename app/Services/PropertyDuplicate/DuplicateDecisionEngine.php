<?php

namespace App\Services\PropertyDuplicate;

final class DuplicateDecisionEngine
{
    public function decide(array $pair, array $photos, ?array $ai = null): string
    {
        if (($ai['source'] ?? null) === 'shared_interiors') {
            return 'clarify';
        }
        // Similarity statistics alone cannot identify a unit or overrule conflicting data.
        if (($ai['source'] ?? null) === 'anonymous_statistics') {
            if ($ai['decision'] === 'different_property' && $ai['confidence'] >= 0.95
                && ! $pair['identity'] && ! $pair['legacy']
                && array_intersect($pair['conflicts'], ['floor', 'rooms', 'unit', 'section', 'block', 'residential_unit_id'])) {
                return 'different';
            }
            $ai = null;
        }
        if ($ai && $ai['decision'] === 'different_property' && ($ai['source'] ?? null) === 'automatic_interiors'
            && $ai['confidence'] >= .90 && count(array_unique($ai['contradictions'] ?? [])) >= 2
            && ! $pair['identity'] && ! $pair['legacy'] && ! $photos['similar'] && empty($pair['shared_photos'])
            && array_intersect($pair['conflicts'], ['floor', 'rooms', 'house', 'geo', 'total_area'])) {
            return 'different';
        }
        if ($pair['conflicts']) {
            if (! $pair['legacy'] && ! $photos['similar'] && array_intersect(['unit', 'section', 'block', 'residential_unit_id', 'residential_block_id', 'residential_section_id'], $pair['conflicts'])) {
                return 'different';
            }

            return 'clarify';
        }
        if (! $pair['physical']) {
            return 'clarify';
        }
        // Exact files may be the same entrance, lift or courtyard. Only classified interiors count.
        if ($pair['identity'] && $photos['interiors'] >= 2) {
            return 'duplicate';
        }
        if ($ai && $this->confirmedByInteriors($pair, $ai)) {
            return 'duplicate';
        }
        if ($ai && $ai['decision'] === 'different_property' && $ai['confidence'] >= 0.98 && count($ai['contradictions']) >= 2 &&
            ! $pair['legacy'] && ! $pair['identity'] && ! $photos['similar']) {
            return 'different';
        }

        return 'clarify';
    }

    public function confirmedByInteriors(array $pair, array $ai): bool
    {
        return ! $pair['conflicts'] && $pair['physical'] && isset($pair['signals']['house'], $pair['signals']['total_floors'])
            && ! in_array($ai['source'] ?? null, ['shared_interiors', 'anonymous_statistics'], true)
            && $ai['decision'] === 'same_property' && $ai['confidence'] >= 0.97 && ! $ai['contradictions']
            && count(array_unique($ai['matched_rooms'])) >= 2 && count(array_unique($ai['evidence'])) >= 2;
    }
}
