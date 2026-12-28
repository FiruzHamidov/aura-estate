<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\UnfinishedApartmentReview;
use App\Services\PropertyDuplicate\UnitClarification;
use App\Models\PropertyModerationCase;
use App\Services\PropertyDuplicate\DuplicateProgress;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard;
use App\Services\PropertyDuplicate\PriorDuplicateDecisions;
use App\Services\PropertyModeration\PropertyModerationService;
use Illuminate\Support\Facades\DB;

final class FinalizePropertyDuplicateCheck
{
    public function stale(object $row): void
    {
        DB::table('property_duplicate_checks')->where('id', $row->id)->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'superseded', 'completed_at' => now(), 'updated_at' => now()]);
    }

    public function handle(object $row, string $decision, array $pairs, bool $secondPass = false): void
    {
        DB::transaction(function () use ($row, $decision, $pairs, $secondPass) {
            $properties = Property::whereIn('id', [$row->property_id, ...array_column($pairs, 'id')])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $properties->get($row->property_id);
            $case = $row->moderation_case_id ? PropertyModerationCase::lockForUpdate()->find($row->moderation_case_id) : null;
            $latest = DB::table('property_duplicate_checks')->where('property_id', $row->property_id)->where('mode', $row->mode)->latest('id')->lockForUpdate()->first();
            if (! $latest || $latest->id != $row->id || ! in_array($latest->status, ['processing', 'queued']) || ! $source ||
                $row->input_hash !== DuplicatePublicationGuard::input($source)) {
                $this->stale($row);

                return;
            }
            if ($latest->decision === 'clarify' && ! $secondPass) {
                return;
            }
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
                if (!$stagedPrice && $decision !== 'failed') {
                    $changed = false;
                    $prior = [];
                    if (collect($pairs)->contains(fn ($pair) => ($pair['photos']['exact'] ?? 0) >= 6)) {
                        $evidence = DB::table('property_duplicate_checks')->where('moderation_case_id', $case->id)
                            ->where('id', '<', $row->id)->where('status', 'completed')->where('input_hash', $row->input_hash)
                            ->latest('id')->value('evidence');
                        $prior = collect(json_decode($evidence ?? '[]', true))->keyBy('id')->all();
                    }
                    foreach ($pairs as $i => $pair) {
                        $other = $properties->get($pair['id']);
                        if (isset($pair['photos'])) {
                            $pairs[$i]['photos'] = array_replace($pair['photos'], \App\Services\PropertyDuplicate\PhotoCategories::summarize($pair));
                        }
                        $previous = $prior[$pair['id']] ?? [];
                        if (\App\Services\PropertyDuplicate\DuplicateDecisionEngine::probable($pair)
                            || (($pair['photos']['exact'] ?? 0) >= 6 && ($previous['input_hash'] ?? null) === $pair['input_hash']
                                && (!empty($previous['probable_duplicate']) || \App\Services\PropertyDuplicate\DuplicateDecisionEngine::probable($previous)))) {
                            $pairs[$i]['probable_duplicate'] = true;
                        }
                        if ($decision === 'clarify' && !$case->escalated_at && !$case->decided_by
                            && count($pairs) < 12
                            && ($reason = UnfinishedApartmentReview::distinction($source, $other, $pairs[$i]))
                            && !UnitClarification::missingPair($case->id, [])
                            && !$case->duplicateCandidates()->whereNotNull('decided_by')->exists()) {
                            $pairs[$i]['decision'] = 'different';
                            $pairs[$i]['distinction'] = $reason;
                        }
                        $verdict = UnitClarification::review($source, $other, $case->id, $pairs[$i]);
                        if ($verdict !== $pair['decision']) {
                            $pairs[$i]['decision'] = $verdict;
                            $changed = true;
                        }
                    }
                    if (collect($pairs)->contains('probable_duplicate', true)) {
                        $decision = 'clarify';
                    } elseif ($changed) {
                        $decision = match (true) {
                            in_array('duplicate', array_column($pairs, 'decision'), true) => 'duplicate',
                            count($pairs) >= 12 || in_array('clarify', array_column($pairs, 'decision'), true) => 'clarify',
                            default => 'unique',
                        };
                    }
                    if ($decision === 'unique' && UnitClarification::missingPair($case->id, $pairs)) {
                        $decision = 'clarify';
                    }
                }
                if (! $stagedPrice && $decision === 'clarify' && count($pairs) === 1 && ! $case->escalated_at
                    && $pairs[0]['decision'] === 'clarify' && empty($pairs[0]['probable_duplicate'])
                    && !UnitClarification::missingPair($case->id, [])
                    && \App\Services\PropertyDuplicate\RepeatSubmission::matches($source, $properties->get($pairs[0]['id']), $pairs[0])
                    && Property::publicSearchable()->whereKey($pairs[0]['id'])->exists()
                    && ! $source->moderationCases()->whereKeyNot($case->id)->exists()
                    && ! $case->duplicateCandidates()->whereNotNull('decided_by')->exists()) {
                    $pairs[0]['repeat_submission'] = true;
                    $pairs[0]['decision'] = $decision = 'duplicate';
                }
                if (! $secondPass && $decision === 'clarify' && collect($pairs)->contains(fn ($entry) => ($entry['ai']['source'] ?? '') === 'automatic_interiors'
                    || (($entry['ai']['source'] ?? '') === 'anonymous_statistics' && ($entry['ai']['decision'] ?? '') === 'uncertain'))) {
                    DB::table('property_duplicate_checks')->where('id', $row->id)->update([
                        'status' => 'processing', 'decision' => 'clarify', 'updated_at' => now(),
                        'evidence' => json_encode($pairs, JSON_THROW_ON_ERROR),
                    ]);
                    DuplicateProgress::stage($row->id, 'additional');
                    ReviewAdditionalInteriors::dispatch($row->id)->onQueue(config('property-duplicates.queue'))->afterCommit();

                    return;
                }
                if ($stagedPrice) {
                    if (($case->proposed_snapshot['price_check_id'] ?? null) !== $row->id ||
                        ($case->proposed_snapshot['price_check_version'] ?? null) !== $case->version) {
                        $this->stale($row);

                        return;
                    }
                    if ($decision === 'unique') {
                        app(PropertyModerationService::class)->approveCheckedPrice($source, $case, $row->id);
                    } elseif ($pairs && in_array($decision, ['duplicate', 'clarify'], true)) {
                        $case->update(['escalated_at' => now(), 'decision_comment' => 'Цена не изменена. Проверьте возможный дубль.', 'version' => $case->version + 1]);
                        $review = $source->moderationCases()->firstOrCreate(['type' => 'duplicate_review', 'status' => 'open'], [
                            'blocking' => false, 'submitted_at' => now(), 'version' => 1, 'reason_codes' => ['duplicate_candidates'],
                        ]);
                        foreach ($pairs as $pair) {
                            if ($pair['decision'] !== 'different') {
                                $review->duplicateCandidates()->firstOrCreate(['candidate_property_id' => $pair['id']], [
                                    'score' => min(100, $pair['score']), 'signals' => $pair['signals'], 'candidate_snapshot' => $pair, 'decision' => 'pending',
                                ]);
                            }
                        }
                        $review->increment('version');
                    }
                } else {
                    app(PropertyModerationService::class)->finishAutomaticReview($source, $case, $decision, $pairs, $row->id);
                }
            }
            $confidence = collect($pairs)->where('decision', $decision)->max('ai.confidence');
            DB::table('property_duplicate_checks')->where('id', $row->id)->update([
                'status' => $decision === 'failed' ? 'failed' : 'completed', 'decision' => $decision, 'confidence' => $confidence,
                'evidence' => json_encode($pairs, JSON_THROW_ON_ERROR), 'updated_at' => now(), 'completed_at' => now(),
            ]);
            if ($row->mode === 'enforce' && in_array($decision, ['unique', 'clarify'], true)) {
                foreach ($source->moderationCases()->open()->where('blocking', true)->get() as $content) {
                    if (ReviewListingChanges::eligible($content)) {
                        ReviewListingChanges::dispatch($row->id, $content->id, $content->version)
                            ->onQueue(config('property-duplicates.queue'))->afterCommit();
                    }
                }
            }
        }, 3);
    }
}
