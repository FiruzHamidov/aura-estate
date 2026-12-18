<?php

namespace App\Console\Commands;

use App\Jobs\GeneratePropertyPhotoFingerprints;
use App\Models\Property;
use App\Models\PropertyModerationCase;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard;
use App\Services\PropertyDuplicate\PhotoFingerprintService;
use App\Services\PropertyDuplicate\PropertyDuplicateAIService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PropertyDuplicateAudit extends Command
{
    protected $signature = 'properties:duplicate-audit {action=report : report, index, shadow, recover, pending} {--after=0} {--limit=100}';

    protected $description = 'Статистика и пакетная проверка объявлений без массового изменения публикаций';

    public function handle(): int
    {
        if (! Schema::hasTable('property_duplicate_checks')) {
            return self::FAILURE;
        }
        $action = $this->argument('action');
        $limit = max(1, min(500, (int) $this->option('limit')));
        $after = max(0, (int) $this->option('after'));
        if ($action === 'report') {
            $this->line('Режим '.config('property-duplicates.mode'));
            $this->table(['Режим', 'Состояние', 'Решение', 'Количество'], DB::table('property_duplicate_checks')
                ->selectRaw('mode,status,decision,count(*) as total')->groupBy('mode', 'status', 'decision')->get()->map(fn ($r) => (array) $r)->all());
            $this->line('Фотографий в индексе '.DB::table('property_photo_fingerprints')->count());
            $this->table(['ИИ сегодня', 'Запросы', 'Резерв в центах', 'Расход USD'], DB::table('property_duplicate_ai_reviews')
                ->where('created_at', '>=', now()->startOfDay())->selectRaw('status,count(*) as total,sum(reserved_cents) as reserved,sum(cost_usd) as cost')
                ->groupBy('status')->get()->map(fn ($r) => (array) $r)->all());

            return self::SUCCESS;
        }
        if (! DuplicatePublicationGuard::enabled() || ! in_array($action, ['shadow', 'index', 'recover', 'pending'], true)) {
            return self::INVALID;
        }
        if ($action === 'pending') {
            if (! config('property-duplicates.ai.enabled') || ! config('property-duplicates.ai.auto_redact')) {
                return self::FAILURE;
            }
            // Explicit audit only. Include historical closed listings without reopening any case.
            $items = DB::table('property_duplicate_candidates as d')
                ->join('property_moderation_cases as c', 'c.id', '=', 'd.moderation_case_id')
                ->where('c.type', 'duplicate_review')->where('c.status', 'open')->where('d.decision', 'pending')
                ->where('d.id', '>', $after)->orderBy('d.id')->limit($limit)
                ->get(['d.id', 'c.property_id', 'd.candidate_property_id']);
            $photos = app(PhotoFingerprintService::class);
            $ai = app(PropertyDuplicateAIService::class);
            $missing = 0;
            foreach ($items as $item) {
                $a = Property::find($item->property_id);
                $b = Property::find($item->candidate_property_id);
                $calls = 0;
                $result = null;
                if ($a && $b) {
                    $left = $photos->forProperty($a);
                    $right = $photos->forProperty($b);
                    $result = $ai->review($a, $b, $left, $right, $calls, applyPublished: false);
                    if (! $result && ! $calls) {
                        $result = $ai->review($a, $b, $left, $right, $calls, anonymous: true, applyPublished: false);
                    }
                }
                $missing += (int) ! $result;
                $this->line(json_encode(['candidate_id' => $item->id, 'property' => $item->property_id,
                    'other' => $item->candidate_property_id, 'result' => $result], JSON_THROW_ON_ERROR));
            }

            return $missing ? self::FAILURE : self::SUCCESS;
        }
        if ($action === 'recover') {
            if (! DuplicatePublicationGuard::enforce()) {
                return self::INVALID;
            }
            $items = PropertyModerationCase::open()->where('blocking', true)->where('type', 'duplicate_review')
                ->whereJsonContains('reason_codes', 'automatic_duplicate_check')->where('id', '>', $after)->orderBy('id')->limit($limit)->get();
            foreach ($items as $item) {
                DB::transaction(function () use ($item) {
                    $source = Property::lockForUpdate()->find($item->property_id);
                    $case = PropertyModerationCase::open()->lockForUpdate()->find($item->id);
                    if (! $source || ! $case || ! $case->blocking || $source->publication_status !== 'pending' || $source->duplicate_of_property_id ||
                        $source->requiresExplicitReopening() || ($source->deal_status ?? 'available') !== 'available') {
                        return;
                    }
                    $row = DB::table('property_duplicate_checks')->where('moderation_case_id', $case->id)->latest('id')->lockForUpdate()->first();
                    if (! $row || $row->status === 'completed' || $row->updated_at > now()->subMinutes(15)->toDateTimeString()) {
                        return;
                    }
                    DB::table('property_duplicate_checks')->where('id', $row->id)->whereIn('status', ['queued', 'processing'])
                        ->update(['status' => 'superseded', 'completed_at' => now(), 'updated_at' => now()]);
                    DuplicatePublicationGuard::schedule($source, $case, true);
                }, 3);
            }
        } else {
            $items = Property::publicSearchable()->where('id', '>', $after)->orderBy('id')->limit($limit)->get();
            foreach ($items as $source) {
                if ($action === 'index') {
                    GeneratePropertyPhotoFingerprints::dispatch($source->id)->onQueue('property-duplicates-backfill');
                } else {
                    DuplicatePublicationGuard::schedule($source, null, false, 'property-duplicates-backfill');
                }
            }
        }
        $this->line('Просмотрено '.$items->count().'. Последний ID '.($items->last()?->id ?? $after));

        return self::SUCCESS;
    }
}
