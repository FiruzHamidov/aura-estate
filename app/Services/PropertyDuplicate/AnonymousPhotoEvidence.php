<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;

/** A one-way projection. No original pixels, hashes, free text, contact details or IDs leave AURA. */
final class AnonymousPhotoEvidence
{
    /** Render a comparison map, never either source. Each tile is the
     * binned distance between two photo fingerprints, without labels or metadata. */
    public function map(array $left, array $right): ?string
    {
        if (! $left || ! $right || ! extension_loaded('gd')) {
            return null;
        }
        $left = array_slice($left, 0, 12);
        $right = array_slice($right, 0, 12);
        $image = imagecreatetruecolor(count($right) * 32, count($left) * 32);
        $comparison = app(PhotoComparisonService::class);
        foreach ($left as $y => $a) {
            foreach ($right as $x => $b) {
                $distance = $comparison->distance($a['phash'], $b['phash'])
                    + $comparison->distance($a['dhash'], $b['dhash']);
                $color = match (true) {
                    $a['sha256'] === $b['sha256'] => 0x006747,
                    $distance <= 14 => 0x69C79B,
                    $distance <= 30 => 0xFFCE70,
                    default => 0xEEEEEE,
                };
                imagefilledrectangle($image, $x * 32, $y * 32, $x * 32 + 30, $y * 32 + 30, $color);
            }
        }
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    public function build(Property $left, Property $right, array $a, array $b): array
    {
        $pair = app(PropertySimilarityScorer::class)->compare($left->getAttributes(), $right->getAttributes());
        $photos = app(PhotoComparisonService::class)->compare($a, $b);
        $flags = ['house', 'unit', 'section', 'block', 'rooms', 'floor', 'total_area', 'total_floors',
            'type_id', 'residential_unit_id', 'residential_complex_id', 'residential_block_id',
            'residential_section_id', 'geo', 'description', 'price'];

        return [
            'floor_gap' => $left->floor > 0 && $right->floor > 0 ? abs($left->floor - $right->floor) : null,
            'same_submitter' => $left->created_by && $left->created_by == $right->created_by,
            'same_developer' => $left->developer_id && $left->developer_id == $right->developer_id,
            'identical_description' => trim((string) $left->description) !== '' && $left->description === $right->description,
            'same_landmark' => trim((string) $left->landmark) !== '' && $left->landmark === $right->landmark,
            'minutes_apart' => $left->created_at && $right->created_at ? (int) abs($left->created_at->diffInMinutes($right->created_at)) : null,
            'reused_photo_counts' => [count(array_filter(array_column($a, 'is_common_image'))), count(array_filter(array_column($b, 'is_common_image')))],
            'matching_fields' => array_values(array_intersect($flags, array_keys($pair['signals']))),
            'different_fields' => array_values(array_intersect($flags, $pair['conflicts'])),
            'same_contact' => $pair['owner'],
            'photo_counts' => [count(array_unique(array_column($a, 'phash'))), count(array_unique(array_column($b, 'phash')))],
            'identical_files' => $photos['exact'],
            'similar_including_identical' => $photos['similar'],
            'verified_interior_matches' => $photos['interiors'],
            'match_distances' => array_slice(array_column($photos['matches'], 2), 0, 32),
        ];
    }
}
