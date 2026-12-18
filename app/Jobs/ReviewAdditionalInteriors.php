<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard as Guard;
use App\Services\PropertyDuplicate\PhotoFingerprintService;
use App\Services\PropertyDuplicate\PropertyDuplicateAIService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ReviewAdditionalInteriors implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $checkId) {}

    public function handle(PhotoFingerprintService $photos, PropertyDuplicateAIService $ai): void
    {
        if (! Guard::enforce() || ! config('property-duplicates.ai.enabled') || ! config('property-duplicates.ai.auto_redact')) {
            return;
        }
        $check = DB::table('property_duplicate_checks')->where('mode', 'enforce')->where('status', 'completed')
            ->where('decision', 'clarify')->find($this->checkId);
        if (! $check || DB::table('property_duplicate_checks')->where('property_id', $check->property_id)
            ->where('mode', 'enforce')->where('id', '>', $check->id)->exists()) {
            return;
        }
        $source = Property::publicSearchable()->find($check->property_id);
        if (! $source || Guard::input($source) !== $check->input_hash) {
            return;
        }
        foreach (json_decode($check->evidence, true, flags: JSON_THROW_ON_ERROR) as $pair) {
            $first = $pair['ai'] ?? null;
            if ($pair['decision'] !== 'clarify' || ! empty($pair['prior_review']) || ! $pair['physical'] || $pair['conflicts']
                || ! isset($pair['signals']['house'], $pair['signals']['total_floors'])
                || ($first['source'] ?? null) !== 'automatic_interiors' || $first['contradictions'] || $first['decision'] === 'different_property') {
                continue;
            }
            $other = Property::publicSearchable()->find($pair['id']);
            if (! $other || Guard::input($other) !== $pair['input_hash']) {
                continue;
            }
            // One additional batch at most, on the same daily budget, outside the publication worker's timeout.
            $additional = static fn (Property $property) => collect($photos->forProperty($property))
                ->whereIn('image_type', ['unknown', 'interior'])->unique('sha256')->skip(6)->values()->all();
            $left = $additional($source);
            $right = $additional($other);
            if (min(count($left), count($right)) >= 2) {
                $calls = 0;
                $ai->review($source, $other, $left, $right, $calls);

                return;
            }
        }
    }
}
