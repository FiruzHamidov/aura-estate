<?php

namespace App\Services\Crm;

use App\Models\Property;
use App\Models\PropertyOwnerCall;
use App\Models\User;
use App\Services\GroupAccess\PropertyWriteLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OwnerCallService
{
    public const WARNING_DAYS = 5;

    public const INTERVAL_DAYS = 10;

    public const GRACE_DAYS = 3;

    public function eligible(Property $property): bool
    {
        if ($property->moderation_status !== Property::PUBLIC_MODERATION_STATUS
            || $property->sold_at !== null || ! ($property->agent_id ?: $property->created_by)) {
            return false;
        }

        // Older catalogues have no publication column. A partial select on a modern
        // catalogue must not be treated as an approved legacy listing.
        if ($property->publication_status !== 'published') {
            return ! Schema::hasColumn('properties', 'publication_status')
                && in_array($property->deal_status, [null, 'available'], true)
                && ($property->status_id === null || $property->status()->whereIn('slug', ['available', 'active'])->exists());
        }

        // A legacy sale, rental or reservation can coexist with approved + published.
        return $property->deal_status === 'available'
            && ($property->status_id === null || $property->status()->where('slug', 'available')->exists());
    }

    /** Existing listings receive a full first interval when control is introduced. */
    public function sync(Property $property): void
    {
        if (! Schema::hasTable('property_call_controls')) {
            return;
        }
        $state = DB::table('property_call_controls')->where('property_id', $property->id)->first();
        $responsible = $property->agent_id ?: $property->created_by;
        $active = $this->eligible($property);
        if (! $active) {
            if ($state) {
                DB::table('property_call_controls')->where('property_id', $property->id)->update(['active' => false]);
            }

            return;
        }
        if (! $state) {
            DB::table('property_call_controls')->insertOrIgnore([
                'property_id' => $property->id, 'responsible_agent_id' => $responsible,
                'started_at' => now(), 'due_at' => now()->addDays(self::INTERVAL_DAYS), 'active' => true,
            ]);
        } elseif (! $state->active || (int) $state->responsible_agent_id !== (int) $responsible) {
            DB::table('property_call_controls')->where('property_id', $property->id)->update([
                'responsible_agent_id' => $responsible, 'started_at' => now(),
                'last_connected_at' => null, 'due_at' => now()->addDays(self::INTERVAL_DAYS),
                'new_assignment' => false, 'active' => true,
            ]);
        }
    }

    public function recordViolation(Property $property): void
    {
        if (CrmAccess::administratorsOnly()) {
            return;
        }

        $state = DB::table('property_call_controls')->where('property_id', $property->id)->first();
        if (! $state || ! $state->active || now()->lt($state->due_at)) {
            return;
        }
        DB::table('property_call_violations')->insertOrIgnore([
            'property_id' => $property->id, 'agent_id' => $state->responsible_agent_id,
            'branch_id' => $property->branch_id, 'branch_group_id' => $property->getRawOriginal('branch_group_id'),
            'due_at' => $state->due_at,
        ]);
    }

    public function present(Property $property, ?User $viewer): ?array
    {
        if (! $viewer || ! app(OwnerCallAccess::class)->enabled($viewer)
            || ! Schema::hasTable('property_call_controls')) {
            return null;
        }
        $state = DB::table('property_call_controls')->where('property_id', $property->id)->first();

        return $this->presentState($property, $state, app(OwnerCallAccess::class)->allows($viewer, $property));
    }

    public function forProperties($properties, ?User $viewer): array
    {
        if (! $viewer || ! app(OwnerCallAccess::class)->enabled($viewer)
            || ! Schema::hasTable('property_call_controls')) {
            return [];
        }
        $allowed = app(OwnerCallAccess::class)->scope(Property::query(), $viewer)
            ->whereKey($properties->modelKeys())->pluck('properties.id')->flip();
        $states = DB::table('property_call_controls')->whereIn('property_id', $properties->modelKeys())->get()->keyBy('property_id');
        $result = [];
        foreach ($properties as $property) {
            $result[$property->id] = $this->presentState($property, $states->get($property->id), $allowed->has($property->id));
        }

        return $result;
    }

    private function presentState(Property $property, ?object $state, bool $canRecord): ?array
    {
        if (! $state || ! $state->active || ! $this->eligible($property)
            || (int) $state->responsible_agent_id !== (int) ($property->agent_id ?: $property->created_by)) {
            return null;
        }
        $due = Carbon::parse($state->due_at);

        return [
            'status' => $due->lte(now()) ? 'overdue' : ($state->new_assignment ? 'new_assignment' : ($due->copy()->subDays(self::INTERVAL_DAYS - self::WARNING_DAYS)->lte(now()) ? 'warning' : 'current')),
            'due_at' => $due->toIso8601String(),
            'transfer_at' => $this->transferAt($state)->toIso8601String(),
            'can_record' => $canRecord,
            'last_connected_at' => $state->last_connected_at ? Carbon::parse($state->last_connected_at)->toIso8601String() : null,
            'responsible_agent_id' => (int) $state->responsible_agent_id,
            'crm_url' => '/profile/crm/owner-calls?property_id='.$property->id,
        ];
    }

    public function transferAt(object $state): Carbon
    {
        return Carbon::parse($state->due_at)->addDays($state->new_assignment ? 0 : self::GRACE_DAYS);
    }

    public function record(User $actor, Property $property, array $data): PropertyOwnerCall
    {
        return DB::transaction(function () use ($actor, $property, $data) {
            [$actor, $property] = app(PropertyWriteLock::class)->acquire($actor, $property);
            abort_unless(app(OwnerCallAccess::class)->allows($actor, $property), 403);
            abort_unless($this->eligible($property), 422, 'Объект больше не находится в работе.');
            abort_unless((int) $data['responsible_agent_id'] === (int) ($property->agent_id ?: $property->created_by),
                409, 'Ответственный изменился. Обновите карточку.');
            $existing = PropertyOwnerCall::where('request_id', $data['request_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->property_id === (int) $property->id
                    && (int) $existing->actor_id === (int) $actor->id
                    && $existing->outcome === $data['outcome'] && $existing->note === trim($data['note']), 409);

                return $existing;
            }
            $this->sync($property);
            $this->recordViolation($property);
            $call = PropertyOwnerCall::create([
                'property_id' => $property->id, 'actor_id' => $actor->id,
                'responsible_agent_id' => $property->agent_id ?: $property->created_by,
                'request_id' => $data['request_id'], 'outcome' => $data['outcome'],
                'note' => trim($data['note']), 'created_at' => now(),
            ]);
            if ($call->outcome === 'connected') {
                DB::table('property_call_controls')->where('property_id', $property->id)->update([
                    'last_connected_at' => now(), 'due_at' => now()->addDays(self::INTERVAL_DAYS), 'new_assignment' => false,
                ]);
            }

            return $call;
        }, 3);
    }
}
