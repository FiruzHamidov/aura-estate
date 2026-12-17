<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;

/** Operator-reviewed derivatives, outside web storage. Never accept a path from a request. */
final class RedactedInteriors
{
    public function __construct(private PhotoFingerprintService $photos) {}

    public function select(Property $property, bool $includeShared = false): array
    {
        $root = config('property-duplicates.ai.reviewed_dir');
        if (! is_string($root) || ! str_starts_with($root, '/') || realpath($root) !== $root
            || str_starts_with($root.'/', public_path().'/') || str_starts_with($root.'/', storage_path('app/public').'/')) {
            return [];
        }

        $result = [];
        $rows = \Illuminate\Support\Facades\DB::table('property_photo_fingerprints')
            ->where('property_id', $property->id)->whereIn('image_type', ['unknown', 'interior'])
            ->when(! $includeShared, fn ($q) => $q->where('is_common_image', false))
            ->get()->keyBy('property_photo_id');
        foreach ($property->photos()->get() as $item) {
            $row = $rows->get($item->id);
            if (! $row || ! preg_match('/^[a-f0-9]{64}$/D', $row->sha256)) {
                continue;
            }
            $file = "$root/{$property->id}-{$item->id}-{$row->sha256}.jpg";
            if (realpath($file) !== $file || ! is_file($file) || filesize($file) > 1048576) {
                continue;
            }
            $original = $this->photos->path($item->file_path);
            if (! $original || ! hash_equals($row->sha256, hash_file('sha256', $original))
                || hash_equals($row->sha256, hash_file('sha256', $file))) {
                continue;
            }
            $size = @getimagesize($file);
            if (! $size || $size[2] !== IMAGETYPE_JPEG || max($size[0], $size[1]) > 512) {
                continue;
            }
            // A fresh encoding drops any metadata from the local redaction tool.
            $preview = $this->photos->preview($file);
            if ($preview) {
                $result[$row->sha256] = ['id' => $item->id, 'image' => $preview, 'shared' => (bool) $row->is_common_image];
            }
            if (count($result) === 4) {
                break;
            }
        }

        return array_values($result);
    }
}
