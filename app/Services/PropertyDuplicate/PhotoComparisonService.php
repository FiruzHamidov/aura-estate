<?php

namespace App\Services\PropertyDuplicate;

final class PhotoComparisonService
{
    public function distance(string $a, string $b): int
    {
        return substr_count(decbin(hexdec(substr($a, 0, 8)) ^ hexdec(substr($b, 0, 8))), '1')
            + substr_count(decbin(hexdec(substr($a, 8)) ^ hexdec(substr($b, 8))), '1');
    }

    public function compare(array $first, array $second): array
    {
        $pairs = [];
        foreach ($first as $a) {
            foreach ($second as $b) {
                if ($a['is_common_image'] || $b['is_common_image']
                    || ! in_array($a['image_type'], ['unknown', 'interior'], true)
                    || ! in_array($b['image_type'], ['unknown', 'interior'], true)) {
                    continue;
                }
                $p = $this->distance($a['phash'], $b['phash']);
                $d = $this->distance($a['dhash'], $b['dhash']);
                if ($p > 6 || $d > 8) {
                    continue;
                }
                $pairs[] = [$p + $d, $a, $b];
            }
        }
        usort($pairs, fn ($a, $b) => $a[0] <=> $b[0]);
        $usedA = [];
        $usedB = [];
        $exact = 0;
        $interiors = 0;
        $matches = [];
        foreach ($pairs as [$dist,$a,$b]) {
            if (isset($usedA[$a['phash']]) || isset($usedB[$b['phash']])) {
                continue;
            }
            $usedA[$a['phash']] = $usedB[$b['phash']] = true;
            $exact += (int) ($a['sha256'] === $b['sha256']);
            $interiors += (int) ($a['image_type'] === 'interior' && $b['image_type'] === 'interior');
            $matches[] = [$a['property_photo_id'], $b['property_photo_id'], $dist];
        }

        return compact('exact', 'interiors', 'matches') + ['similar' => count($matches)];
    }
}
