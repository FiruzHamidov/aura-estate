<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicateDecisionEngine;
use App\Services\PropertyDuplicate\DuplicateProgress;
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
        $check = $this->pending();
        if (! $check) {
            return;
        }
        $pairs = json_decode($check->evidence, true, flags: JSON_THROW_ON_ERROR);
        try {
            $this->review($check, $pairs, $photos, $ai);
            $decision = match (true) {
                in_array('duplicate', array_column($pairs, 'decision'), true) => 'duplicate',
                count($pairs) >= 12 || in_array('clarify', array_column($pairs, 'decision'), true) => 'clarify',
                default => 'unique',
            };
            app(FinalizePropertyDuplicateCheck::class)->handle($check, $decision, $pairs, true);
        } finally {
            DuplicateProgress::stage($this->checkId, null);
        }
    }

    private function pending(): ?object
    {
        return DB::table('property_duplicate_checks')->where('status', 'processing')->where('decision', 'clarify')->find($this->checkId);
    }

    public function failed(?\Throwable $error): void
    {
        if ($row = $this->pending()) {
            app(FinalizePropertyDuplicateCheck::class)->handle($row, 'clarify', json_decode($row->evidence, true), true);
        }
        DuplicateProgress::stage($this->checkId, null);
    }

    private function review(object $check, array &$pairs, PhotoFingerprintService $photos, PropertyDuplicateAIService $ai): void
    {
        if (! Guard::enforce() || ! config('property-duplicates.ai.enabled') || ! config('property-duplicates.ai.auto_redact')) {
            return;
        }
        $source = Property::find($check->property_id);
        if (! $source || Guard::input($source) !== $check->input_hash) {
            return;
        }
        foreach ($pairs as &$pair) {
            $first = $pair['ai'] ?? null;
            if ($pair['decision'] !== 'clarify' || ! empty($pair['prior_review']) ||
                 !in_array($first['source'] ?? null, ['automatic_interiors','anonymous_statistics'], true) || ! empty($first['contradictions']) || $first['decision'] === 'different_property') {
                continue;
            }
            $other = Property::publicSearchable()->find($pair['id']);
            if (! $other || Guard::input($other) !== $pair['input_hash']) {
                continue;
            }
            // One additional batch at most, on the same daily budget, outside the publication worker's timeout.
            $additional = static fn (Property $property) => collect($photos->forProperty($property))
                ->where('is_common_image', false)->whereIn('image_type', ['unknown', 'interior'])->unique('sha256')->skip(4)->values()->all();
            $left = $additional($source);
            $right = $additional($other);
            // One listing may have fewer views. Compare the new set against its original counterpart.
            if (max(count($left), count($right)) >= 2) {
                if (count($left) < 2) {
                    $left = $photos->forProperty($source);
                }
                if (count($right) < 2) {
                    $right = $photos->forProperty($other);
                }
                $calls = 0;
                $next = $ai->review($source, $other, $left, $right, $calls, applyPublished: false);
                if ($next && $next['source'] === 'automatic_interiors') {
                    $pair['first_ai'] = $first;
                    $pair['ai'] = $next;
                    $engine = app(DuplicateDecisionEngine::class);
                    $verdict = $engine->decide($pair, $pair['photos'], $next);
                    if ($first['decision'] !== 'same_property' && $next['decision'] === 'different_property'
                        && count(array_unique($next['contradictions'] ?? [])) >= 2) {
                        $verdict = $engine->separateFloors($source, $other, $pair, $pair['photos'], $next, $verdict);
                    }
                    // Opposite visual verdicts still need a human.
                    if ($verdict !== 'different' || $first['decision'] !== 'same_property') {
                        $pair['decision'] = $verdict;
                    }
                }

                return;
            }
        }
    }
}
