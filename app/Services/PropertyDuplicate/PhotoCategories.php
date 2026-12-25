<?php

namespace App\Services\PropertyDuplicate;

/** Advisory labels for redacted previews only. Never elevate them to staff-verified fingerprints. */
final class PhotoCategories
{
    private const COMMON = ['facade', 'yard', 'parking', 'entrance', 'lift', 'stairs', 'plan', 'render', 'unfinished'];
    private const PRIVATE_ROOMS = ['kitchen', 'bathroom', 'bedroom', 'living_room', 'private_hall', 'private_other'];

    public const LABELS = [...self::COMMON, ...self::PRIVATE_ROOMS, 'window_view', 'unknown'];

    public static function apply(array &$result, array $sets): bool
    {
        foreach (['a', 'b'] as $side => $key) {
            $labels = $result['types_'.$key] ?? null;
            if (!is_array($labels) || !array_is_list($labels) || count($labels) !== count($sets[$side])) return false;
            foreach ($labels as $i => $label) {
                if (!in_array($label, self::LABELS, true)) return false;
                $result['photo_categories'][$sets[$side][$i]['id']] = $label;
            }
            $result['private_'.$key] = array_values(array_filter($result['private_'.$key],
                fn ($position) => in_array($labels[$position-1], self::PRIVATE_ROOMS, true)));
            unset($result['types_'.$key]);
        }
        return true;
    }

    public static function summarize(array $pair): array
    {
        $labels = ($pair['ai']['photo_categories'] ?? []) + ($pair['first_ai']['photo_categories'] ?? []);
        $common = $private = 0;
        foreach ($pair['photos']['matches'] ?? [] as [$a, $b]) {
            $left = $labels[$a] ?? 'unknown';
            $right = $labels[$b] ?? 'unknown';
            if (in_array($left, self::COMMON, true) && in_array($right, self::COMMON, true)) $common++;
            if (in_array($left, self::PRIVATE_ROOMS, true) && in_array($right, self::PRIVATE_ROOMS, true)) $private++;
        }
        return ['common_matches'=>$common, 'private_matches'=>$private];
    }
}
