<?php

namespace App\Services;

use App\Models\PropertyLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Refunds remain in cancelled_deposit_refunds, linked through the cancellation's property_log_id. */
final class DepositHistory
{
    public function record(PropertyLog $log, array $before, array $after): void
    {
        $received = fn ($row) => ($row['deposit_received_at'] ?? $row['deposit_taken_at'] ?? null)
            && ($row['deposit_amount'] ?? 0) > 0;
        $closed = fn ($row) => in_array($row['deal_status'] ?? $row['moderation_status'] ?? null, ['sold', 'rented'], true);
        if ((! $received($before) && ! $received($after)) || ! Schema::hasTable('property_deposit_events')) {
            return;
        }

        $events = [];
        if ($received($after) && ! $received($before)) {
            $events['received'] = $after;
        }
        if ($closed($after) && ! $closed($before) && $received($after)) {
            $events['credited'] = $after;
        }
        if ($closed($before) && ! $closed($after)) {
            $events['reversed'] = $before;
        }
        if (CancelledDepositRecorder::isCancellation($before, $after)) {
            $events['cancelled'] = $before;
        }
        if (! $events && $received($after)) {
            foreach (['deposit_received_at', 'deposit_taken_at', 'deposit_user_id', 'deposit_amount', 'deposit_currency'] as $field) {
                if (($before[$field] ?? null) != ($after[$field] ?? null)) {
                    $events['corrected'] = $after;
                }
            }
        }
        foreach ($events as $event => $data) {
            DB::table('property_deposit_events')->insert([
                'property_id' => $log->property_id, 'property_log_id' => $log->id, 'event' => $event,
                'recipient_id' => $data['deposit_user_id'] ?? null, 'amount' => $data['deposit_amount'] ?? null,
                'currency' => $data['deposit_currency'] ?? null,
                'received_at' => $data['deposit_received_at'] ?? $data['deposit_taken_at'] ?? null,
                'created_at' => $log->created_at,
            ]);
        }
    }
}
