<?php

use App\Models\Property;
use App\Services\Kpi\ResultFactService;
use App\Services\SaleCommissionPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('properties', 'sale_commission_policy')) Schema::table('properties', function (Blueprint $table) {
            $table->json('sale_commission_policy')->nullable();
            $table->json('sale_commission_participants')->nullable();
            $table->decimal('received_commission_amount', 16, 2)->nullable();
            $table->string('received_commission_currency', 3)->nullable();
        });
        if (! Schema::hasTable('sale_commission_policy_history')) Schema::create('sale_commission_policy_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->json('policy');
            $table->timestamp('created_at');
        });
        // Reconcile live sale records and append ledger revisions. Closed KPI snapshots stay immutable.
        Property::query()->where('moderation_status', 'sold')->whereNull('sale_commission_policy')->orderBy('id')->chunkById(100, function ($properties) {
            foreach ($properties as $property) {
                DB::transaction(function () use ($property) {
                    $property = Property::query()->lockForUpdate()->find($property->id);
                    if (! $property || $property->moderation_status !== 'sold' || $property->sale_commission_policy) return;
                    $policy = app(SaleCommissionPolicy::class);
                    $before = ['company_commission_amount' => $property->company_commission_amount,
                        'company_commission_currency' => $property->company_commission_currency,
                        'participants' => Schema::hasTable('property_agent_sales')
                            ? DB::table('property_agent_sales')->where('property_id', $property->id)->get()->toArray() : []];
                    $property->sale_commission_participants = json_encode(array_map(fn ($row) => [
                        'agent_id' => $row->agent_id, 'role' => $row->role ?? 'assistant',
                        'commission_amount' => $row->agent_commission_amount ?? null, 'paid_at' => $row->agent_paid_at ?? null,
                    ], $before['participants']), JSON_THROW_ON_ERROR);
                    $property->received_commission_amount = $property->company_commission_amount;
                    $property->received_commission_currency = $property->company_commission_currency;
                    $property->sale_commission_policy = json_encode(SaleCommissionPolicy::DEFAULTS);
                    $policy->prepare($property);
                    DB::table('properties')->where('id', $property->id)->update([
                        'sale_commission_participants' => $property->sale_commission_participants,
                        'sale_commission_policy' => $property->sale_commission_policy,
                        'received_commission_amount' => $property->received_commission_amount,
                        'received_commission_currency' => $property->received_commission_currency,
                        'company_commission_amount' => $property->company_commission_amount,
                        'company_commission_currency' => $property->company_commission_currency,
                    ]);
                    $policy->syncParticipants($property);
                    if (Schema::hasTable('property_logs')) {
                        DB::table('property_logs')->insert(['property_id' => $property->id, 'user_id' => null,
                            'action' => 'sale_commission_policy_migration',
                            'changes' => json_encode(['sale_commission' => ['old' => $before, 'new' => $policy->calculate($property)]], JSON_THROW_ON_ERROR),
                            'created_at' => now(), 'updated_at' => now()]);
                    }
                    app(ResultFactService::class)->record($property, 'sale-commission-policy-v1-'.$property->id);
                });
            }
        });
    }

    public function down(): void
    {
        if (DB::table('properties')->whereNotNull('sale_commission_policy')->exists()) {
            throw new LogicException('Сделки уже используют новую комиссию. Откат требует сохранения фактических оплат и ручной финансовой сверки.');
        }
        Schema::dropIfExists('sale_commission_policy_history');
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn(['sale_commission_policy', 'sale_commission_participants', 'received_commission_amount', 'received_commission_currency']));
    }
};
