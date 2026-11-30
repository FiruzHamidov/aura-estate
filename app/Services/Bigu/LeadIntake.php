<?php

namespace App\Services\Bigu;

use App\Models\BiguConnection;
use App\Models\Lead;
use App\Models\Property;
use App\Services\Crm\AuditLogger;
use App\Services\GroupAccess\GroupRecordWriteLock;
use App\Support\ClientPhone;
use App\Support\LeadAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeadIntake
{
    public function accept(BiguConnection $connection, array $data, string $key): array
    {
        // Client-controlled keys cannot collide with website or other realtors' requests.
        $keyHash = hash('sha256', 'bigu:'.$connection->id.':'.$key);
        $data['phone'] = ClientPhone::normalize($data['phone']);
        $data['name'] = trim($data['name']);
        ksort($data);
        $fingerprint = hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($connection, $data, $keyHash, $fingerprint) {
            [$user] = app(GroupRecordWriteLock::class)->acquire($connection->user, null, $connection->user_id, null);
            // Recheck under locks: revocation/dismissal must win over a queued write.
            $current = BiguConnection::query()->lockForUpdate()->findOrFail($connection->id);
            abort_unless($current->usable() && hash_equals($current->token_hash, $connection->token_hash), 401, 'BIGU_UNAUTHENTICATED');
            abort_unless(config('bigu.enabled') && $user->status === 'active' && ! $user->isDeletedAccount()
                && $user->hasPermission('integrations.bigu.connect'), 403, 'BIGU_ACCESS_REVOKED');
            $access = app(LeadAccess::class);
            $access->ensureAction($user, 'create');
            $ownership = $access->normalizeCreationData([
                'responsible_agent_id' => $user->id, 'branch_id' => $user->branch_id,
                'branch_group_id' => $user->branch_group_id,
            ], $user);
            $access->validateMutationTargets($user, $ownership);

            DB::table('lead_intakes')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'key_hash' => $keyHash, 'payload_hash' => $fingerprint,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $receipt = DB::table('lead_intakes')->where('key_hash', $keyHash)->lockForUpdate()->first();
            abort_unless($receipt && hash_equals($receipt->payload_hash, $fingerprint), 409, 'BIGU_IDEMPOTENCY_CONFLICT');
            if ($receipt->lead_id !== null) {
                return $this->receipt($receipt->id, (int) $receipt->lead_id, true);
            }

            // Revalidate availability on submission; an interest is not a confirmed booking.
            if (! empty($data['property_id'])) {
                Property::query()->publicSearchable()->whereKey($data['property_id'])->firstOrFail();
            }
            $lead = Lead::create($ownership + [
                'full_name' => $data['name'], 'phone' => '+'.$data['phone'], 'phone_normalized' => $data['phone'],
                'note' => $data['comment'] ?? null, 'source' => 'bigu-'.$data['channel'],
                'status' => Lead::STATUS_ASSIGNED, 'first_contact_due_at' => now()->addMinutes(Lead::DEFAULT_FIRST_CONTACT_SLA_MINUTES),
                'last_activity_at' => now(),
                'meta' => [
                    'intake_id' => $receipt->id, 'intent' => $data['intent'],
                    'property_id' => $data['property_id'] ?? null,
                    'bigu' => ['connection_id' => $connection->id, 'company_id' => $connection->company_id,
                        'conversation_id' => $data['conversation_id'], 'channel' => $data['channel']],
                    'consent' => ['accepted' => true, 'version' => $data['consent_version'], 'accepted_at' => now()->toIso8601String()],
                ],
            ]);
            DB::table('lead_intakes')->where('id', $receipt->id)->update(['lead_id' => $lead->id, 'updated_at' => now()]);
            app(AuditLogger::class)->log($lead, $user, 'created', [], [
                'source' => $lead->source, 'responsible_agent_id' => $user->id,
            ], 'Заявка принята из Bigu.', ['connection_id' => $connection->id]);

            return $this->receipt($receipt->id, $lead->id, false);
        }, 3);
    }

    private function receipt(string $request, int $lead, bool $replayed): array
    {
        return ['request_id' => $request, 'lead_id' => $lead, 'status' => 'accepted', 'booking_confirmed' => false, 'replayed' => $replayed];
    }
}
