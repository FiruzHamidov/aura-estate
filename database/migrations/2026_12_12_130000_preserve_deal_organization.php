<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('property_deal_organizations', function (Blueprint $table) {
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->json('rop_ids');
            $table->primary(['property_id', 'user_id']);
            $table->index(['branch_group_id', 'branch_id']);
        });
        // Preserve recorded history; never rewrite financial facts or closed periods.
        if (Schema::hasTable('kpi_result_facts')) {
            app(\App\Services\Kpi\ResultFactService::class)->currentQuery()->where('state', 'active')
                ->orderBy('facts.id')->chunk(200, function ($facts) {
                    foreach ($facts as $fact) {
                        $property = DB::table('properties')->where('id', $fact->property_id)->first();
                        if ($property) app(\App\Services\DealOrganization::class)->save($property, $fact);
                    }
                });
        }
        DB::table('properties')->whereIn('moderation_status', ['sold', 'rented'])
            ->whereNotIn('id', DB::table('property_deal_organizations')->select('property_id'))
            ->orderBy('id')->chunkById(200, function ($properties) {
                foreach ($properties as $property) {
                    $id = app(\App\Services\SalesAttributionService::class)->primarySellerId($property);
                    $user = \App\Models\User::find($id);
                    if (!$user) continue;
                    $at = $property->sold_at ? \Carbon\CarbonImmutable::parse($property->sold_at, config('app.timezone')) : \Carbon\CarbonImmutable::now();
                    $service = app(\App\Services\DealOrganization::class);
                    $scope = $service->userAt($user, $at);
                    $service->save($property, (object) ($scope + ['user_id' => $id, 'state' => 'active', 'closed_at' => $at->utc()->toDateTimeString()]));
                }
            });
    }

    public function down(): void { Schema::dropIfExists('property_deal_organizations'); }
};
