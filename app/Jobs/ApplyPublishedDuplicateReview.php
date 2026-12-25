<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\UnitClarification;
use App\Services\PropertyDuplicate\PriorDuplicateDecisions;
use App\Models\PropertyModerationCase;
use App\Services\PropertyDuplicate\DuplicateDecisionEngine;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard as Guard;
use App\Services\PropertyDuplicate\PhotoComparisonService;
use App\Services\PropertyDuplicate\PhotoFingerprintService;
use App\Services\PropertyDuplicate\PropertySimilarityScorer;
use App\Services\PropertyModeration\PropertyModerationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ApplyPublishedDuplicateReview implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $reviewId, public array $inputs, public array $digests) {}

    public function handle(PhotoFingerprintService $photos, PropertySimilarityScorer $scorer, DuplicateDecisionEngine $engine, PropertyModerationService $moderation): void
    {
        if (! Guard::enforce() || ! config('property-duplicates.ai.enabled') || ! config('property-duplicates.ai.auto_redact')) {
            return;
        }

        $review = DB::table('property_duplicate_ai_reviews')->where('status', 'completed')->find($this->reviewId);
        $ai = json_decode($review->result ?? 'null', true);
        if (($ai['source'] ?? null) !== 'automatic_interiors' || $ai['decision'] !== 'same_property') {
            return;
        }

        $ids = [$review->property_id, $review->candidate_property_id];
        $photoIds = json_decode($review->photo_ids, true, flags: JSON_THROW_ON_ERROR);
        // Check the actual bytes outside the transaction. Never rely on a reused photo ID.
        $files = DB::table('property_photos')->whereIn('property_id', $ids)->whereIn('id', $photoIds)->pluck('file_path', 'id');
        foreach ($photoIds as $id) {
            $file = isset($files[$id]) ? $photos->path($files[$id]) : null;
            if (! $file || ! isset($this->digests[$id]) || hash_file('sha256', $file) !== $this->digests[$id]) {
                return;
            }
        }

        DB::transaction(function () use ($ids, $ai, $photoIds, $scorer, $engine, $moderation) {
            $properties = Property::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($properties->count() !== 2 || Property::publicSearchable()->whereIn('id', $ids)->count() !== 2) {
                return;
            }

            [$original, $copy] = $properties->all();
            if (UnitClarification::shell($original) || UnitClarification::shell($copy) || ! $original->created_at || ! $copy->created_at || $original->created_at->gt($copy->created_at)) {
                return;
            }
            $remaining = $photoIds;
            $sets = [];
            foreach ($properties as $property) {
                if ($property->publication_status !== 'published' || $property->moderation_status !== Property::PUBLIC_MODERATION_STATUS
                    || $property->deal_status !== 'available' || $property->duplicate_of_property_id || $property->requiresExplicitReopening()
                    || $property->moderationCases()->open()->exists() || Guard::input($property) !== ($this->inputs[$property->id] ?? null)) {
                    return;
                }
                $current = DB::table('property_photo_fingerprints as f')
                    ->join('property_photos as p', 'p.id', '=', 'f.property_photo_id')
                    ->where('p.property_id', $property->id)->where('f.property_id', $property->id)
                    ->whereIn('p.id', $photoIds)->where('f.is_common_image', false)->whereIn('f.image_type', ['unknown', 'interior'])
                    ->lockForUpdate()->get(['f.*']);
                $sets[$property->id] = $current->map(fn ($row) => (array) $row)->all();
                $current = $current->pluck('sha256', 'property_photo_id');
                if ($current->unique()->count() < 2 || array_diff_assoc($current->all(), $this->digests)) {
                    return;
                }
                $remaining = array_diff($remaining, $current->keys()->all());
            }
            if ($remaining || in_array($original->id, PriorDuplicateDecisions::cleared($copy->id), true)) {
                return;
            }

            $pair = $scorer->compare($copy->getAttributes(), $original->getAttributes()) + ['legacy' => false];
            // Require the visual decision itself to qualify, without the exact-file shortcut.
            if (! $engine->confirmedByInteriors($pair, $ai)) {
                return;
            }
            $pair += ['id' => $original->id, 'input_hash' => $this->inputs[$original->id], 'decision' => 'duplicate',
                'photos' => app(PhotoComparisonService::class)->compare($sets[$copy->id], $sets[$original->id]),
                'ai' => $ai, 'ai_review_id' => $this->reviewId];
            // A repeated complete photo set needs human attribution, even on late confirmation.
            $pair['photos']['exact'] = max($pair['photos']['exact'], count(array_unique(array_intersect(
                $copy->photos()->join('property_photo_fingerprints as f','f.property_photo_id','=','property_photos.id')->reorder()->pluck('f.sha256')->all(),
                $original->photos()->join('property_photo_fingerprints as f','f.property_photo_id','=','property_photos.id')->reorder()->pluck('f.sha256')->all()
            ))));
            $decision = 'duplicate';
            if ($engine::probable($pair)) {
                $pair['probable_duplicate'] = true;
                $pair['decision'] = $decision = 'clarify';
                $copy->forceFill(['publication_status'=>'pending','moderation_status'=>'pending']);
            }
            $case = PropertyModerationCase::create([
                'property_id' => $copy->id, 'type' => 'duplicate_review', 'status' => 'open', 'blocking' => true,
                'submitted_at' => now(), 'baseline_snapshot' => $copy->approved_content_snapshot,
                'proposed_snapshot' => $copy->approved_content_snapshot, 'reason_codes' => ['automatic_duplicate_check'], 'version' => 1,
            ]);
            $check = DB::table('property_duplicate_checks')->insertGetId([
                'property_id' => $copy->id, 'mode' => 'enforce', 'moderation_case_id' => $case->id,
                'input_hash' => $this->inputs[$copy->id], 'algorithm_version' => config('property-duplicates.version'),
                'status' => 'completed', 'decision' => $decision, 'confidence' => $ai['confidence'],
                'evidence' => json_encode([$pair], JSON_THROW_ON_ERROR), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $moderation->finishAutomaticReview($copy, $case, $decision, [$pair], $check);
        }, 3);
    }
}
