<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PhotoFingerprintService
{
    public const VERSION = 'phash-1';

    public function path(string $relative): ?string
    {
        $disk = Storage::disk('public');
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($relative));

        return $root && $file && str_starts_with($file, $root.DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
    }

    private function read(string $file): ?\GdImage
    {
        if (! extension_loaded('gd') || filesize($file) > 20 * 1024 * 1024) {
            return null;
        }
        $size = @getimagesize($file);
        if (! $size || $size[0] * $size[1] > 20000000 || min($size[0], $size[1]) < 32
            || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            return null;
        }

        return @imagecreatefromstring(file_get_contents($file)) ?: null;
    }

    public function preview(string $file): ?string
    {
        if (! $image = $this->read($file)) {
            return null;
        }
        $ratio = min(1, 512 / max(imagesx($image), imagesy($image)));
        $small = imagescale($image, max(1, (int) (imagesx($image) * $ratio)), max(1, (int) (imagesy($image) * $ratio)));
        if (! $small) {
            return null;
        }
        ob_start();
        imagejpeg($small, null, 82);

        return 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
    }

    private function hex(array $bits): string
    {
        return implode('', array_map(fn ($chunk) => dechex(bindec(implode('', $chunk))), array_chunk($bits, 4)));
    }

    public function fingerprint(string $file): ?array
    {
        if (! $image = $this->read($file)) {
            return null;
        }
        $square = imagescale($image, 32, 32, IMG_BILINEAR_FIXED);
        $small = imagescale($image, 9, 8, IMG_BILINEAR_FIXED);
        if (! $square || ! $small) {
            return null;
        }
        imagefilter($square, IMG_FILTER_GRAYSCALE);
        imagefilter($small, IMG_FILTER_GRAYSCALE);
        $diff = [];
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $diff[] = (int) ((imagecolorat($small, $x, $y) & 255) > (imagecolorat($small, $x + 1, $y) & 255));
            }
        }
        // Separable low-frequency 2D DCT. Exclude the DC coefficient from the median.
        static $cos = [];
        if (! $cos) {
            for ($u = 0; $u < 8; $u++) {
                for ($i = 0; $i < 32; $i++) {
                    $cos[$u][$i] = cos(M_PI * (2 * $i + 1) * $u / 64);
                }
            }
        }
        $rows = [];
        $values = [];
        for ($y = 0; $y < 32; $y++) {
            $row = [];
            for ($x = 0; $x < 32; $x++) {
                $row[] = imagecolorat($square, $x, $y) & 255;
            }
            for ($u = 0; $u < 8; $u++) {
                $sum = 0;
                foreach ($row as $x => $brightness) {
                    $sum += $brightness * $cos[$u][$x];
                }
                $rows[$u][$y] = $sum;
            }
        }
        for ($v = 0; $v < 8; $v++) {
            foreach ($rows as $row) {
                $sum = 0;
                foreach ($row as $y => $value) {
                    $sum += $value * $cos[$v][$y];
                }
                $values[] = $sum;
            }
        }
        $ac = array_slice($values, 1);
        sort($ac);

        return ['sha256' => hash_file('sha256', $file), 'phash' => $this->hex(array_map(fn ($v) => (int) ($v > $ac[31]), $values)),
            'dhash' => $this->hex($diff), 'is_common_image' => array_sum($diff) < 4 || array_sum($diff) > 60];
    }

    public function forProperty(Property $property): array
    {
        if (! config('property-duplicates.photos')) {
            return [];
        }
        $old = DB::table('property_photo_fingerprints')->where('property_id', $property->id)->get()->keyBy('property_photo_id');
        $result = [];
        $photos = $property->photos()->get();
        $removed = $old->keys()->diff($photos->pluck('id'));
        if ($removed->isNotEmpty()) {
            DB::table('property_photo_fingerprints')->where('property_id', $property->id)->whereIn('property_photo_id', $removed)->delete();
        }
        foreach ($photos as $photo) {
            $file = $this->path($photo->file_path);
            if (! $file) {
                continue;
            }
            $key = hash('sha256', self::VERSION.'|'.$photo->file_path.'|'.filesize($file).'|'.filemtime($file));
            $row = $old->get($photo->id);
            if (! $row || $row->source_key !== $key) {
                if (! $hash = $this->fingerprint($file)) {
                    continue;
                }
                foreach (str_split($hash['phash'], 4) as $i => $band) {
                    $hash['band_'.$i] = hexdec($band);
                }
                $data = $hash + ['source_key' => $key, 'property_id' => $property->id, 'property_photo_id' => $photo->id,
                    'algorithm_version' => self::VERSION, 'processed_at' => now(), 'image_type' => 'unknown',
                    'verified_by' => null, 'external_review_allowed_at' => null];
                DB::table('property_photo_fingerprints')->upsert([$data], ['property_photo_id']);
                $row = (object) $data;
            }
            if (! $row->is_common_image && ! in_array($row->image_type, ['facade', 'yard', 'plan', 'render', 'document', 'excluded'])) {
                $result[] = (array) $row;
            }
        }
        if (! $result) {
            return [];
        }
        $common = DB::table('property_photo_fingerprints')->whereIn('sha256', array_column($result, 'sha256'))
            ->groupBy('sha256')->havingRaw('count(distinct property_id) >= 3')->pluck('sha256')->all();
        if ($common) {
            DB::table('property_photo_fingerprints')->whereIn('sha256', $common)->update(['is_common_image' => true]);
        }

        return array_values(array_filter($result,fn ($r) => ! in_array($r['sha256'],$common,true)));
    }
}
