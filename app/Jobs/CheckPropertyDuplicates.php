<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\PropertyDuplicate\DuplicateProgress;
use App\Services\PropertyDuplicate\CandidateFinder;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard;
use App\Services\PropertyDuplicate\PhotoFingerprintService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class CheckPropertyDuplicates implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    public array $backoff = [15, 60, 180];

    public function __construct(public int $checkId) {}

    public function handle(CandidateFinder $finder, PhotoFingerprintService $photos, ComparePropertyPhotos $compare, FinalizePropertyDuplicateCheck $finalize): void
    {
        $row = DB::table('property_duplicate_checks')->find($this->checkId);
        if (! $row || ! in_array($row->status, ['queued', 'processing'])) {
            return;
        }
        if (! DuplicatePublicationGuard::enabled() || (in_array($row->mode, ['enforce', 'price'], true) && ! DuplicatePublicationGuard::enforce())) {
            $finalize->stale($row);

            return;
        }
        $source = Property::find($row->property_id);
        if (! $source || DuplicatePublicationGuard::input($source) !== $row->input_hash) {
            $finalize->stale($row);

            return;
        }
        if ($row->mode === 'price') {
            $case = $source->moderationCases()->open()->where('type', 'price_increase')->find($row->moderation_case_id);
            if (! $case || ($case->proposed_snapshot['price_check_id'] ?? null) !== $row->id
                || ($case->proposed_snapshot['price_check_version'] ?? null) !== $case->version) {
                $finalize->stale($row);

                return;
            }
            // Price is a similarity signal. Compare the proposed values in memory only.
            $source->forceFill(array_intersect_key($case->proposed_snapshot['staged_fields'] ?? [], array_flip(['price', 'discount_price', 'currency'])));
        }
        DB::table('property_duplicate_checks')->where('id', $row->id)->where('status', 'queued')->update(['status' => 'processing', 'updated_at' => now()]);
        DuplicateProgress::stage($row->id, 'details');
        $known = app(\App\Services\PropertyDuplicateService::class)->find($source->getAttributes(), $source->id)->pluck('id')->all();
        DuplicateProgress::stage($row->id, 'photos');
        $images = $photos->forProperty($source);
        $matches = $finder->find($source, $known, $images);
        $pairs = [];
        $aiCalls = 0;
        $visualAttempts = 0;
        foreach ($matches->take(12) as $match) {
            $other = Property::find($match['id']);
            if (! $other) {
                continue;
            }
            // Of two simultaneous new entries, only the later one waits on the earlier one.
            if ($other->publication_status === 'pending' && $other->id > $source->id && ! $other->approved_content_snapshot && ! $source->approved_content_snapshot) {
                continue;
            }
            // Live shadow checks may evaluate AI without changing publication. Never send batch audits.
            $allowExternal = in_array($row->mode, ['enforce', 'price'], true) || $this->queue === config('property-duplicates.queue');
            // Bound CPU time even when a cached AI result does not count as a new call.
            if ($allowExternal && config('property-duplicates.ai.auto_redact')) {
                $allowExternal = $visualAttempts++ < 2;
            }
            $pair = $compare->handle($source, $other, $images, $match, $aiCalls, $allowExternal, $this->checkId);
            $pairs[] = $pair;
        }
        $decision = match (true) {
            in_array('duplicate', array_column($pairs, 'decision')) => 'duplicate',
            $matches->count() > 12 || in_array('clarify', array_column($pairs, 'decision')) => 'clarify',
            default => 'unique',
        };
        $finalize->handle($row, $decision, $pairs);
    }

    public function failed(?\Throwable $error): void
    {
        $row = DB::table('property_duplicate_checks')->find($this->checkId);
        if ($row) {
            app(FinalizePropertyDuplicateCheck::class)->handle($row,'failed',[]);
        }
    }
}
