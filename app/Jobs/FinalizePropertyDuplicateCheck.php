<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicateProgress;
use App\Services\PropertyDuplicate\PriorDuplicateDecisions;
use App\Models\PropertyModerationCase;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard;
use App\Services\PropertyModeration\PropertyModerationService;
use Illuminate\Support\Facades\DB;

final class FinalizePropertyDuplicateCheck
{
    public function stale(object $row): void
    {
        DB::table('property_duplicate_checks')->where('id', $row->id)->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'superseded', 'completed_at' => now(), 'updated_at' => now()]);
    }

    public function handle(object $row, string $decision, array $pairs): void
    {
        DB::transaction(function () use ($row, $decision, $pairs) {
            $properties = Property::whereIn('id', [$row->property_id, ...array_column($pairs, 'id')])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $properties->get($row->property_id);
            $case = $row->moderation_case_id ? PropertyModerationCase::lockForUpdate()->find($row->moderation_case_id) : null;
            $latest = DB::table('property_duplicate_checks')->where('property_id', $row->property_id)->where('mode', $row->mode)->latest('id')->lockForUpdate()->first();
            if (! $latest || $latest->id != $row->id || ! in_array($latest->status, ['processing', 'queued']) || ! $source ||
                $row->input_hash !== DuplicatePublicationGuard::input($source)) {
                $this->stale($row);

                return;
            }
            $additional = false;
            if (in_array($row->mode, ['enforce', 'price'], true)) {
                $stagedPrice = $row->mode === 'price';
                if (! DuplicatePublicationGuard::enforce() || ! $case || $case->property_id != $source->id || $case->type !== ($stagedPrice ? 'price_increase' : 'duplicate_review') ||
                    $case->blocking === $stagedPrice || $case->status !== 'open' || $source->publication_status !== ($stagedPrice ? 'published' : 'pending') || $source->requiresExplicitReopening()
                    || ($source->deal_status ?? 'available') !== 'available' || $source->moderation_status === 'deposit' || $source->duplicate_of_property_id) {
                    $this->stale($row);

                    return;
                }
                $cleared = PriorDuplicateDecisions::cleared($source->id);
                foreach ($pairs as $pair) {
                    $target = $properties->get($pair['id']);
                    if (! $target || in_array($target->id, $cleared, true) || DuplicatePublicationGuard::input($target) !== $pair['input_hash'] ||
                        ($pair['decision'] === 'duplicate' && (! Property::publicSearchable()->whereKey($target->id)->exists() || $target->duplicate_of_property_id))) {
                        $this->stale($row);
                        $price = $stagedPrice ? $case : $source->moderationCases()->open()
                            ->where('type', PropertyModerationCase::TYPE_PRICE_INCREASE)->lockForUpdate()->first();
                        $bound = $price && ($price->proposed_snapshot['price_check_id'] ?? null) === $row->id
                            && ($price->proposed_snapshot['price_check_version'] ?? null) === $price->version;
                        if (! $stagedPrice || $bound) {
                            DuplicatePublicationGuard::schedule($source, $case, true, price: $bound ? $price : null);
                        }

                        return;
                    }
                }
                if ($stagedPrice) {
                    if ($decision === 'unique') {
                        app(PropertyModerationService::class)->approveCheckedPrice($source, $case, $row->id);
                    }
                } else {
                    $additional = $decision === 'clarify' && collect($pairs)->contains('ai.source', 'automatic_interiors');
                    app(PropertyModerationService::class)->finishAutomaticReview($source, $case, $decision, $pairs, $row->id, $additional);
                }
            }
            $confidence = collect($pairs)->where('decision', $decision)->max('ai.confidence');
            DB::table('property_duplicate_checks')->where('id', $row->id)->update([
                'status' => $decision === 'failed' ? 'failed' : 'completed', 'decision' => $decision, 'confidence' => $confidence,
                'evidence' => json_encode($pairs, JSON_THROW_ON_ERROR), 'updated_at' => now(), 'completed_at' => now(),
            ]);
            if ($additional) {
                DuplicateProgress::stage($row->id, 'additional');
                ReviewAdditionalInteriors::dispatch($row->id)->onQueue(config('property-duplicates.queue'))->afterCommit();
            }
        }, 3);
    }
}
