<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cancelled_deposits', function (Blueprint $t) {
            $t->id();
            // No cascading FKs: accounting history survives removal of CRM records.
            $t->unsignedBigInteger('property_log_id')->unique();
            $t->unsignedBigInteger('property_id')->index();
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('branch_group_id')->nullable();
            $t->dateTime('cancelled_at')->index();
            $t->json('snapshot');
            $t->index(['branch_id', 'branch_group_id', 'cancelled_at'], 'cancelled_deposits_scope');
        });
        app(\App\Services\CancelledDepositRecorder::class)->backfill();
    }
    public function down(): void { Schema::dropIfExists('cancelled_deposits'); }
};
