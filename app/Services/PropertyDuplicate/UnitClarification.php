<?php

namespace App\Services\PropertyDuplicate;

use App\Models\Property;
use App\Models\PropertyModerationCase;
use App\Models\User;
use App\Services\PropertyModeration\PropertyModerationAccess;
use App\Services\PropertyModeration\PropertyModerationService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class UnitClarification
{
    public static function shell(Property $p): bool
    {
        return (int) $p->repair_type_id === 7;
    }

    public static function fields(Property $p, PropertyModerationCase $case, User $user, int $target): array
    {
        if (!$case->blocking || $case->status !== 'open' || $p->publication_status !== 'pending'
            || !Schema::hasTable('property_unit_answers')) return [];

        $access = app(PropertyModerationAccess::class);
        $owner = in_array($user->id, [(int) $p->agent_id, (int) $p->created_by], true) && $access->canEdit($user, $p);
        $supervisor = $access->canClarifyAsSupervisor($user, $p);
        if (!$owner && !$supervisor && !$access->canModerate($user, $p)) return [];
        $answer = self::answer($case->id, $target);
        if ($answer) return ['answer' => $answer];

        return ['supervisor_clarification' => $supervisor, 'owner_clarification' => $owner,
            'can_clarify' => ($owner || $supervisor) && !$case->escalated_at && !$case->decided_by
            && $p->moderation_status === 'pending' && !$p->duplicate_of_property_id
            && !$p->requiresExplicitReopening() && ($p->deal_status ?? 'available') === 'available'
            && in_array('automatic_duplicate_check', $case->reason_codes ?? [], true)
            && !$case->duplicateCandidates()->whereNotNull('decided_by')->exists()
            && $case->duplicateCandidates()->where('candidate_property_id', $target)->where('decision','pending')->exists()];
    }

    private static function answer(int $case, int $target): ?array
    {
        $value = DB::table('property_unit_answers')->where('case_id', $case)->where('candidate_id', $target)->value('answer');
        return $value ? json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /** Caller holds the property lock. The current, scoped match is the authority, never the supplied ID. */
    public function submit(Property $p, User $user, array $data): void
    {
        $status = app(DuplicateStatus::class)->present($p, $user);
        $target = (int) $data['candidate_id'];
        $match = collect($status['matches'] ?? [])->firstWhere('id', $target);
        abort_unless(($match['can_clarify'] ?? false) && $status['version'] == $data['version']
            && $status['check_id'] == $data['check_id'], 409);
        if (!empty($match['supervisor_clarification']) && empty($match['owner_clarification'])) {
            abort_unless(in_array($data['kind'], ['unit', 'section', 'block', 'position', 'same'], true), 409);
        }
        $case = PropertyModerationCase::lockForUpdate()->findOrFail($status['case_id']);
        $row = DB::table('property_duplicate_checks')->find($status['check_id']);
        $pair = collect(json_decode($row->evidence, true))->firstWhere('id', $target);
        $other = Property::lockForUpdate()->findOrFail($target);
        abort_unless($case->version == $data['version'] && $row->status === 'completed'
            && $row->input_hash === DuplicatePublicationGuard::input($p)
            && $pair['input_hash'] === DuplicatePublicationGuard::input($other), 409);

        $answer = ['kind' => $data['kind']];
        if ($data['kind'] !== 'same') {
            $answer['current'] = trim($data['current'] ?? '');
            $answer['other'] = trim($data['other'] ?? '');
            abort_if(!$answer['current'] || mb_strtolower($answer['current']) === mb_strtolower($answer['other']), 422);
        }
        DB::table('property_unit_answers')->insert([
            'case_id' => $case->id, 'candidate_id' => $target, 'check_id' => $row->id,
            'actor_id' => $user->id, 'created_at' => now(),
            'answer' => Crypt::encryptString(json_encode($answer, JSON_THROW_ON_ERROR)),
        ]);
        $service = app(PropertyModerationService::class);
        $service->auditPropertyEvent($p, $user, 'unit_clarified', ['case_id'=>$case->id, 'candidate_id'=>$target, 'kind'=>$data['kind']]);
        if ($data['kind'] === 'same' || !empty($match['probable_duplicate'])) {
            $note = $data['kind'] === 'same'
                ? "Сотрудник подтвердил совпадение с №$target."
                : "Вероятный дубль. Получено уточнение по совпадению с №$target.";
            $case->update(['escalated_at'=>now(), 'version'=>$case->version+1,
                'decision_comment'=>"$note Требуется проверка администратора."]);
        } else {
            abort_unless($service->recheckPending($p), 409);
        }
    }

    public static function missingPair(int $case, array $pairs): bool
    {
        return Schema::hasTable('property_unit_answers') && DB::table('property_unit_answers')
            ->where('case_id', $case)->whereNotIn('candidate_id', array_column($pairs, 'id'))->exists();
    }

    /** Shared layouts and developer photos cannot identify an unfinished unit. */
    public static function review(Property $source, Property $target, int $case, array $pair): string
    {
        if (!empty($pair['probable_duplicate']) || DuplicateDecisionEngine::probable($pair)) return 'clarify';
        $shell = self::shell($source) || self::shell($target);
        $decision = $shell && $pair['decision'] === 'duplicate' ? 'clarify' : $pair['decision'];
        if (!Schema::hasTable('property_unit_answers')) return $decision;
        $answer = self::answer($case, $target->id);
        if (!$answer) return $decision;
        $previous = DB::table('property_unit_answers as a')
            ->join('property_duplicate_checks as c', 'c.id', '=', 'a.check_id')
            ->where('a.case_id', $case)->where('a.candidate_id', $target->id)->first(['c.input_hash','c.evidence']);
        $old = collect(json_decode($previous->evidence, true))->firstWhere('id', $target->id);
        if ($previous->input_hash !== DuplicatePublicationGuard::input($source)
            || ($old['input_hash'] ?? null) !== $pair['input_hash']) return 'clarify';
        $key = $answer['kind'];
        if ($decision === 'different' && !in_array($key, ['same','mistake'], true)
            && ($pair['ai']['decision'] ?? '') !== 'same_property'
            && ($pair['first_ai']['decision'] ?? '') !== 'same_property') return 'different';
        if (!in_array($key, ['block','section','unit'], true) || !empty($pair['legacy'])
            || ($pair['ai']['decision'] ?? '') === 'same_property'
            || !empty($pair['signals']['unit']) || !empty($pair['signals']['residential_unit_id'])) return 'clarify';

        // A claim alone never clears a match. Require independently recorded, differing identifiers.
        $parser = new AddressNormalizer;
        $a = $parser->parse($source->address)[$key];
        $b = $parser->parse($target->address)[$key];
        return $a && $b && $a !== $b && ctype_digit($a) && ctype_digit($b) && (int)$a !== (int)$b
            && $a === mb_strtolower($answer['current']) && $b === mb_strtolower($answer['other'])
            && in_array($key, $pair['conflicts'] ?? [], true) ? 'different' : 'clarify';
    }
}
