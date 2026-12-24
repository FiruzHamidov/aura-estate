<?php

namespace App\Jobs;

use App\Models\Property;
use App\Models\PropertyModerationCase;
use App\Services\PropertyDuplicate\DuplicatePublicationGuard as Guard;
use App\Services\PropertyDuplicate\PropertyDuplicateAIService;
use App\Services\PropertyModeration\PropertyModerationService;
use App\Support\InternationalPhone;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ReviewListingChanges implements ShouldQueue
{
    use Queueable;

    private const MEDIA = ['changed:photos_added', 'changed:photos', 'changed:photo_deleted', 'changed:photos_reordered', 'changed:listing_media_or_relations_changed'];

    private const PHONE = 'quality:suspicious_owner_phone';

    private const FIELDS = ['total_area', 'floor', 'total_floors', 'rooms', 'developer_id'];

    public function __construct(public int $checkId, public int $caseId, public int $version) {}

    public static function eligible(PropertyModerationCase $case): bool
    {
        $codes = $case->reason_codes;
        if (! $codes || ! $case->blocking || $case->escalated_at || $case->status !== 'open' || isset($case->proposed_snapshot['staged_fields'])) {
            return false;
        }

        return match ($case->type) {
            'initial_review' => $codes === [self::PHONE],
            'content_review' => ! array_diff($codes, [...self::MEDIA, self::PHONE, 'changed:total_area', 'changed:total_floors', 'changed:developer_id']),
            default => false,
        };
    }

    private function current(Property $p, PropertyModerationCase $case): ?object
    {
        $row = DB::table('property_duplicate_checks')->where('property_id', $p->id)->where('mode', 'enforce')->latest('id')->first();
        if (! $row || $row->id != $this->checkId || $row->status !== 'completed' || ! in_array($row->decision, ['unique', 'clarify'], true)
            || ! Guard::enforce() || $p->publication_status !== 'pending' || $p->moderation_status !== 'pending'
            || ($p->deal_status ?? 'available') !== 'available' || $p->duplicate_of_property_id || $p->requiresExplicitReopening()
            || $case->version != $this->version || ! self::eligible($case) || Guard::input($p) !== $row->input_hash) {
            return null;
        }

        return $row;
    }

    public function handle(PropertyDuplicateAIService $ai, PropertyModerationService $service): void
    {
        $case = PropertyModerationCase::find($this->caseId);
        $p = $case?->property;
        if (! $p || ! $this->current($p, $case)) {
            return;
        }
        $numeric = static fn (array $data) => array_map(static fn ($v) => is_numeric($v) ? (float) $v : null, array_intersect_key($data, array_flip(self::FIELDS)));
        $phone = in_array(self::PHONE, $case->reason_codes, true);
        $media = (bool) array_intersect(self::MEDIA, $case->reason_codes);
        $facts = [
            'checks' => $case->reason_codes,
            'before' => $numeric($case->baseline_snapshot ?? []),
            'after' => $numeric($p->getAttributes()),
            'phone_valid' => $phone ? InternationalPhone::e164($p->owner_phone) !== null : null,
            'phone_digits' => $phone ? strlen(preg_replace('/\D/', '', (string) $p->owner_phone)) : null,
            'photo_count' => $p->photos()->count(),
        ];
        $result = $ai->reviewChanges($p, $facts, $media, $this->checkId);
        $safe = ($result['decision'] ?? '') === 'approve' && $result['reason'] === 'consistent' && $result['confidence'] >= .97
            && (! $phone || $facts['phone_valid']) && (! $media || $result['preview_count'] >= 2)
            && (! in_array('changed:total_area', $case->reason_codes, true) || $p->total_area > 0)
            && (! in_array('changed:total_floors', $case->reason_codes, true) || ($p->total_floors > 0 && $p->total_floors >= $p->floor));
        DB::transaction(function () use ($p, $safe, $service, $result) {
            $locked = Property::lockForUpdate()->find($p->id);
            $case = $locked?->moderationCases()->lockForUpdate()->find($this->caseId);
            if (! $case || ! ($check = $this->current($locked, $case))) {
                return;
            }
            if ($safe && $check->decision === 'unique' && $service->approveListingChanges($locked, $case, $check->id)) {
                return;
            }
            $comment = match (true) {
                ! $result => 'ИИ не завершил проверку. Требуется решение администратора.',
                $check->decision !== 'unique' => 'Сначала администратор должен проверить возможный дубль.',
                $safe => 'Есть другие ограничения публикации. Требуется решение администратора.',
                default => 'ИИ не подтвердил изменения с достаточной уверенностью. Требуется решение администратора.',
            };
            $case->update(['decision_comment' => $comment, 'escalated_at' => now(), 'version' => $case->version + 1]);
        }, 3);
    }
}
