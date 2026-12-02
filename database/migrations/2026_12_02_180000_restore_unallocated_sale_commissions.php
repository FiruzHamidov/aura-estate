<?php

use App\Models\Property;
use App\Services\Kpi\ResultFactService;
use App\Services\SaleCommissionPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Property::query()->where('moderation_status', 'sold')->whereNotNull('sale_commission_policy')
            ->whereNotNull('sale_commission_participants')->orderBy('id')->chunkById(100, function ($properties) {
                foreach ($properties as $candidate) {
                    DB::transaction(function () use ($candidate) {
                        $property = Property::query()->lockForUpdate()->find($candidate->id);
                        if (! $property || $property->moderation_status !== 'sold') return;
                        $raw = $property->sale_commission_participants;
                        $before = is_array($raw) ? $raw : json_decode($raw ?? '[]', true);
                        $policy = app(SaleCommissionPolicy::class);
                        if (! $before || $policy->manualParticipants($property) !== []) return;
                        // Preserve the received fee and the company's recorded income.
                        $property->sale_commission_participants = '[]';
                        DB::table('properties')->where('id', $property->id)->update(['sale_commission_participants' => '[]']);
                        $policy->syncParticipants($property);
                        if (Schema::hasTable('property_logs')) {
                            DB::table('property_logs')->insert([
                                'property_id' => $property->id, 'user_id' => null, 'action' => 'restore_unallocated_sale_commissions',
                                'changes' => json_encode(['participants' => ['old' => $before, 'new' => $policy->calculate($property)['participant_commissions']]], JSON_THROW_ON_ERROR),
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                        app(ResultFactService::class)->record($property, 'restore-unallocated-sale-commissions-'.$property->id);
                    });
                }
            });
    }

    public function down(): void
    {
        throw new LogicException('Восстановленные выплаты и финансовые ревизии требуют сверки; автоматический откат запрещён.');
    }
};
