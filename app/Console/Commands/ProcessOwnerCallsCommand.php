<?php

namespace App\Console\Commands;

use App\Models\Property;
use App\Models\User;
use App\Services\Crm\OwnerCallAccess;
use App\Services\Crm\OwnerCallService;
use App\Services\Crm\OwnerCallTransferService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ProcessOwnerCallsCommand extends Command
{
    protected $signature = 'properties:process-owner-calls';

    protected $description = 'Initialize owner call control, warn at 10 days, transfer at 13 days and retry received objects after 3 days';

    public function handle(OwnerCallService $calls, OwnerCallTransferService $transfers): int
    {
        if (\App\Services\Crm\CrmAccess::administratorsOnly()) {
            $this->info('Owner call automation paused while CRM is administrators-only.');

            return self::SUCCESS;
        }

        // Initialize the complete inventory before evaluating candidate eligibility.
        Property::query()->orderBy('id')->chunkById(200, function ($properties) use ($calls) {
            foreach ($properties as $property) {
                DB::transaction(function () use ($calls, $property) {
                    $fresh = Property::whereKey($property->id)->lockForUpdate()->first();
                    if ($fresh) {
                        $calls->sync($fresh);
                        $calls->recordViolation($fresh);
                    }
                });
            }
        });
        $count = 0;
        DB::table('property_call_controls')->where('active', true)->where('due_at', '<=', now())
            ->orderBy('property_id')->chunkById(100, function ($states) use ($calls, $transfers, &$count) {
                foreach ($states as $state) {
                    $property = Property::find($state->property_id);
                    if (! $property) {
                        continue;
                    }
                    $this->notice($property, $state->responsible_agent_id, 'overdue', $state->due_at);
                    if (now()->lt($calls->transferAt($state))) {
                        continue;
                    }
                    if ($transfers->transfer($property->id)) {
                        $count++;

                        continue;
                    }
                    $current = DB::table('property_call_controls')->where('property_id', $property->id)->first();
                    if (! $current || ! $current->active || $current->due_at !== $state->due_at) {
                        continue;
                    }
                    User::whereHas('role', fn ($q) => $q->whereIn('slug', ['rop', 'branch_director', 'admin', 'superadmin']))
                        ->where('status', User::STATUS_ACTIVE)->each(function ($user) use ($property, $state) {
                            if (app(OwnerCallAccess::class)->allows($user, $property)) {
                                $this->notice($property, $user->id, 'no_recipient', $state->due_at);
                            }
                        });
                }
            }, 'property_id');
        DB::table('property_call_notices')->whereNull('delivered_at')->orderBy('id')->chunkById(100, function ($notices) {
            foreach ($notices as $notice) {
                try {
                    DB::transaction(function () use ($notice) {
                        $locked = DB::table('property_call_notices')->where('id', $notice->id)->lockForUpdate()->first();
                        if (! $locked || $locked->delivered_at) {
                            return;
                        }
                        $recipient = User::find($locked->recipient_id);
                        $property = Property::find($locked->property_id);
                        $send = $recipient && $property;
                        if ($send && in_array($locked->event, ['overdue', 'no_recipient'], true)) {
                            $state = DB::table('property_call_controls')->where('property_id', $property->id)->first();
                            $send = $state && $state->active && now()->gte($state->due_at)
                                && str_ends_with($locked->event_key, ':'.$state->due_at);
                            if ($send && $locked->event === 'overdue') {
                                $send = (int) $state->responsible_agent_id === (int) $recipient->id;
                            }
                        }
                        if ($send) {
                            app(NotificationService::class)->notifyOwnerCallControl(
                                $recipient, $property, $locked->event, $locked->event_key
                            );
                        }
                        DB::table('property_call_notices')->where('id', $locked->id)->update(['delivered_at' => now()]);
                    }, 3);
                } catch (\Throwable $exception) {
                    Log::error('Owner call notification pending retry', ['notice_id' => $notice->id, 'exception' => $exception::class]);
                }
            }
        });
        $this->info('Transferred: '.$count);

        return self::SUCCESS;
    }

    private function notice(Property $property, int $recipientId, string $event, string $dueAt): void
    {
        DB::table('property_call_notices')->insertOrIgnore([
            'property_id' => $property->id, 'recipient_id' => $recipientId,
            'event' => $event, 'event_key' => implode(':', [$property->id, $recipientId, $event, $dueAt]),
            'created_at' => now(),
        ]);
    }
}
