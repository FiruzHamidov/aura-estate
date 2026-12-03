<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_call_transfers', function (Blueprint $table) {
            $table->unsignedBigInteger('to_branch_id')->nullable()->index();
            $table->unsignedBigInteger('to_branch_group_id')->nullable()->index();
        });
        // Previously all transfers stayed within the source branch/group.
        DB::table('property_call_transfers')->update([
            'to_branch_id' => DB::raw('branch_id'), 'to_branch_group_id' => DB::raw('branch_group_id'),
        ]);
        // Preserve the actual assignment time; do not grant a fresh interval at deploy.
        DB::table('property_call_controls')->where('new_assignment', true)->where('active', true)
            ->orderBy('property_id')->chunkById(200, function ($states) {
                foreach ($states as $state) {
                    DB::table('property_call_controls')->where('property_id', $state->property_id)
                        ->where('new_assignment', true)->where('due_at', $state->due_at)
                        ->update(['due_at' => Carbon::parse($state->started_at)->addDays(3)]);
                }
            }, 'property_id');
    }

    public function down(): void
    {
        Schema::table('property_call_transfers', function (Blueprint $table) {
            $table->dropIndex(['to_branch_id']);
            $table->dropIndex(['to_branch_group_id']);
            $table->dropColumn(['to_branch_id', 'to_branch_group_id']);
        });
        DB::table('property_call_controls')->where('new_assignment', true)->where('active', true)
            ->orderBy('property_id')->chunkById(200, function ($states) {
                foreach ($states as $state) {
                    DB::table('property_call_controls')->where('property_id', $state->property_id)
                        ->where('new_assignment', true)->where('due_at', $state->due_at)
                        ->update(['due_at' => Carbon::parse($state->started_at)->addDays(10)]);
                }
            }, 'property_id');
    }
};
