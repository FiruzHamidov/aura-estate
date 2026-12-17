<?php

namespace App\Jobs;

use App\Models\Property;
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
        if (! DuplicatePublicationGuard::enabled() || ($row->mode === 'enforce' && ! DuplicatePublicationGuard::enforce())) {
            $finalize->stale($row);

            return;
        }
        $source = Property::find($row->property_id);
        if (! $source || DuplicatePublicationGuard::input($source) !== $row->input_hash) {
            $finalize->stale($row);

            return;
        }
        DB::table('property_duplicate_checks')->where('id', $row->id)->where('status', 'queued')->update(['status' => 'processing', 'updated_at' => now()]);
        $known = app(\App\Services\PropertyDuplicateService::class)->find($source->getAttributes(), $source->id)->pluck('id')->all();
        $images = $photos->forProperty($source);
        $matches = $finder->find($source, $known, $images);
        // Do not automatically reinstate a match dismissed by a human or reversed on appeal.
        $cleared = DB::table('property_duplicate_candidates as d')
            ->join('property_moderation_cases as c', 'c.id', '=', 'd.moderation_case_id')
            ->where('c.property_id', $source->id)->whereIn('d.candidate_property_id', $matches->keys())
            ->where(fn ($q) => $q->whereNotNull('d.reversed_at')->orWhere(fn ($v) => $v->where('d.decision', 'not_duplicate')->whereNotNull('d.decided_by')))
            ->pluck('d.candidate_property_id')->all();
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
            $allowExternal = $row->mode === 'enforce' || $this->queue === config('property-duplicates.queue');
            // Bound CPU time even when a cached AI result does not count as a new call.
            if ($allowExternal && config('property-duplicates.ai.auto_redact')) {
                $allowExternal = $visualAttempts++ < 2;
            }
            $pair = $compare->handle($source, $other, $images, $match, $aiCalls, $allowExternal);
            if (in_array($other->id, $cleared) && $pair['decision'] === 'duplicate') {
                $pair['decision'] = 'clarify';
                $pair['prior_review'] = true;
            }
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
