<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('property_agent_sales')) {
            return;
        }
        // The business owner confirmed historical amounts were entered in somoni.
        // Preserve the original labels and amounts; this is not an FX conversion.
        if (! Schema::hasTable('property_commission_currency_corrections')) {
            Schema::create('property_commission_currency_corrections', function (Blueprint $table) {
                $table->unsignedBigInteger('participant_id')->primary();
                $table->unsignedBigInteger('property_id')->index();
                $table->unsignedBigInteger('agent_id');
                $table->string('previous_currency', 3)->nullable();
                $table->decimal('amount', 15, 2)->nullable();
                $table->timestamp('corrected_at');
            });
        }
        $propertyIds = DB::table('property_agent_sales')
            ->where(fn ($q) => $q->where('agent_commission_currency', '!=', 'TJS')->orWhereNull('agent_commission_currency'))
            ->pluck('property_id');
        $hasFacts = Schema::hasColumn('kpi_result_facts', 'participant_commissions');
        if ($hasFacts) {
            // Include current snapshots whose former participant has since been removed.
            $facts = DB::table('kpi_result_facts as facts')->whereNotNull('participant_commissions')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('kpi_result_facts as newer')
                    ->whereColumn('newer.property_id', 'facts.property_id')->whereColumn('newer.id', '>', 'facts.id'))
                ->get(['property_id', 'participant_commissions']);
            $propertyIds = $propertyIds->merge($facts->filter(fn ($fact) => $this->correctedSnapshot($fact->participant_commissions) !== null)->pluck('property_id'));
        }
        foreach ($propertyIds->unique()->sort()->values() as $propertyId) {
            DB::transaction(function () use ($propertyId, $hasFacts) {
                // Match the deal writer's lock order. Keep user edit dates unchanged.
                DB::table('properties')->where('id', $propertyId)->lockForUpdate()->first();
                $rows = DB::table('property_agent_sales')->where('property_id', $propertyId)
                    ->where(fn ($q) => $q->where('agent_commission_currency', '!=', 'TJS')->orWhereNull('agent_commission_currency'))
                    ->lockForUpdate()->get();
                foreach ($rows as $row) {
                    DB::table('property_commission_currency_corrections')->insertOrIgnore([
                        'participant_id' => $row->id, 'property_id' => $row->property_id, 'agent_id' => $row->agent_id,
                        'previous_currency' => $row->agent_commission_currency, 'amount' => $row->agent_commission_amount,
                        'corrected_at' => now(),
                    ]);
                }
                DB::table('property_agent_sales')->whereIn('id', $rows->pluck('id'))->update(['agent_commission_currency' => 'TJS']);
                if (! $hasFacts) {
                    return;
                }
                $previous = DB::table('kpi_result_facts')->where('property_id', $propertyId)->latest('id')->lockForUpdate()->first();
                $snapshot = $this->correctedSnapshot($previous?->participant_commissions);
                if ($snapshot === null) {
                    return;
                }
                // Append a financial correction, preserving closure, scope, state and sale credits.
                $revision = (array) $previous;
                unset($revision['id']);
                DB::table('kpi_result_facts')->insert(array_replace($revision, [
                    'source_event' => 'participant-tjs-correction-'.$previous->id,
                    'supersedes_id' => $previous->id, 'participant_commissions' => $snapshot,
                    'recorded_by' => null,
                    'reason' => 'Исправлена ошибочная валюта комиссий участников: суммы вводились в сомони, без пересчёта.',
                    'created_at' => now(), 'updated_at' => now(),
                ]));
            }, 3);
        }
        if (Schema::hasTable('agent_rating_state')) {
            DB::table('agent_rating_state')->where('key', 'synced_at')->update(['value' => 0]);
        }
    }

    private function correctedSnapshot(?string $snapshot): ?string
    {
        if ($snapshot === null) {
            return null;
        }
        $rows = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows)) {
            return null;
        }
        $changed = false;
        foreach ($rows as &$row) {
            if (($row['currency'] ?? null) !== 'TJS') {
                $row['currency'] = 'TJS';
                $changed = true;
            }
        }
        unset($row);

        return $changed ? json_encode($rows, JSON_THROW_ON_ERROR) : null;
    }

    public function down(): void
    {
        // A code rollback must not reinstate the confirmed currency error or erase its audit.
    }
};
