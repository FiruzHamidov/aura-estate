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
        if ($pair['conflicts']) {
            if (! $pair['legacy'] && ! $photos['similar'] && array_intersect(['unit', 'section', 'block', 'residential_unit_id', 'residential_block_id', 'residential_section_id'], $pair['conflicts'])) {
                return 'different';
            }

            return 'clarify';
        }
        if (! $pair['physical']) {
            return 'clarify';
        }
        if ($pair['identity'] && ($pair['owner'] || $photos['interiors'] >= 2)
            && ($photos['exact'] >= 2 || $photos['interiors'] >= 2)) {
            return 'duplicate';
        }
        if ($ai && $ai['confidence'] >= 0.97 && ! $ai['contradictions'] && count(array_unique($ai['matched_rooms'])) >= 2 && count(array_unique($ai['evidence'])) >= 2 &&
            isset($pair['signals']['house'],$pair['signals']['total_floors']) && $ai['decision'] === 'same_property') {
            return 'duplicate';
        }
        if ($ai && $ai['decision'] === 'different_property' && $ai['confidence'] >= 0.98 && count($ai['contradictions']) >= 2 &&
            ! $pair['legacy'] && ! $pair['identity'] && ! $photos['similar']) {
            return 'different';
        }

        return 'clarify';
    }
}
