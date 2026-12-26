<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advertising_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->unsignedBigInteger('property_id')->index();
            $table->unsignedBigInteger('received_by');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable();
            $table->string('kind', 10);
            $table->date('paid_on')->index();
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('company_minor');
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 500)->nullable();
        });
        Schema::create('advertising_payouts', function (Blueprint $table) {
            $table->foreignId('payment_id')->constrained('advertising_payments');
            $table->unsignedBigInteger('agent_id')->index();
            $table->unsignedBigInteger('amount_minor');
            $table->unique(['payment_id', 'agent_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advertising_payouts');
        Schema::dropIfExists('advertising_payments');
    }
};
