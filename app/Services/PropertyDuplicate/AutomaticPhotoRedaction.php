<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

final class AutomaticPhotoRedaction
{
    public function __construct(private PhotoFingerprintService $photos) {}

    private function previews(Property $property, array $rows): array
    {
        $files = $property->photos()->pluck('file_path', 'id');
        $previews = [];
        foreach ($rows as $item) {
            if ($item['is_common_image'] || ! in_array($item['image_type'], ['unknown', 'interior'], true)) {
                continue;
            }
            $id = $item['property_photo_id'];
            $file = isset($files[$id]) ? $this->photos->path($files[$id]) : null;
            if (! $file || ! hash_equals($item['sha256'], hash_file('sha256', $file))) {
                continue;
            }
            $image = $this->photos->preview($file);
            if ($image && hash_equals($item['sha256'], hash_file('sha256', $file))) {
                $previews[$item['sha256']] = [$id, substr($image, strlen('data:image/jpeg;base64,'))];
            }
            if (count($previews) === 6) {
                break;
            }
        }

        return array_values($previews);
    }

    public function select(Property $source, Property $other, array $left, array $right): array
    {
        $empty = [[], []];
        try {
            $sides = [$this->previews($source, $left), $this->previews($other, $right)];
            if (count($sides[0]) < 2 || ($source->id !== $other->id && count($sides[1]) < 2)) {
                return $empty;
            }
            $batch = array_column(array_merge(...$sides), 1);
            $process = new Process(['/usr/bin/env', '-i', 'OPENBLAS_NUM_THREADS=1', 'OMP_NUM_THREADS=1',
                '/opt/aura-redaction/bin/python', '-I', '-B', base_path('deploy/redaction/redact.py')]);
            $process->setTimeout(11)->setInput(json_encode($batch, JSON_THROW_ON_ERROR))->mustRun();
            $result = json_decode($process->getOutput(), true, 3, JSON_THROW_ON_ERROR);

            $sets = $this->validate($sides, $result);
            // Another upload may have made a photo common while detection was running.
            foreach ([$source, $other] as $side => $property) {
                $ids = array_column($sets[$side], 'id');
                $valid = \Illuminate\Support\Facades\DB::table('property_photo_fingerprints as f')
                    ->join('property_photos as p', 'p.id', '=', 'f.property_photo_id')
                    ->where('p.property_id', $property->id)->where('f.property_id', $property->id)
                    ->whereIn('p.id', $ids)->where('f.is_common_image', false)
                    ->whereIn('f.image_type', ['unknown', 'interior'])->pluck('f.sha256', 'p.id');
                $expected = array_column($side ? $right : $left, 'sha256', 'property_photo_id');
                foreach ($ids as $id) {
                    if ($valid->get($id) !== ($expected[$id] ?? null)) {
                        return $empty;
                    }
                }
            }

            return $sets;
        } catch (\Throwable $e) {
            // Process errors may contain image bytes. Log only the error type.
            Log::warning('Duplicate photo redaction unavailable', ['type' => $e::class]);

            return $empty;
        }
    }

    public function validate(array $sides, array $result): array
    {
        $batch = array_column(array_merge(...$sides), 1);
        if (count($result) !== count($batch) || ! array_is_list($result)) {
            return [[], []];
        }
        $sets = [[], []];
        $index = 0;
        foreach ($sides as $side => $rows) {
            foreach ($rows as [$id]) {
                $image = $result[$index++];
                if (! is_string($image) || strlen($image) > 700000 || in_array($image, $batch, true)) {
                    continue;
                }
                $bytes = base64_decode($image, true);
                $size = $bytes ? @getimagesizefromstring($bytes) : false;
                if (! $size || $size[2] !== IMAGETYPE_JPEG || max($size[0], $size[1]) > 512 || count($sets[$side]) >= 4) {
                    continue;
                }
                $sets[$side][] = ['id' => $id, 'image' => 'data:image/jpeg;base64,'.$image, 'shared' => false];
            }
        }

        return $sets;
    }
}
