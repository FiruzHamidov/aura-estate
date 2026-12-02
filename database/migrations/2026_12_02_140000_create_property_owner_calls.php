<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_call_controls', function (Blueprint $table) {
            $table->foreignId('property_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('responsible_agent_id')->index();
            $table->timestamp('started_at');
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamp('due_at')->index();
            $table->boolean('new_assignment')->default(false);
            $table->boolean('active')->default(true)->index();
        });
        Schema::create('property_call_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('from_agent_id')->index();
            $table->unsignedBigInteger('to_agent_id')->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable()->index();
            $table->timestamp('created_at');
        });
        Schema::create('property_call_violations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('agent_id')->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('branch_group_id')->nullable()->index();
            $table->timestamp('due_at');
            $table->unique(['property_id', 'agent_id', 'due_at'], 'owner_call_violation_unique');
        });
        Schema::create('property_call_notices', function (Blueprint $table) {
            $table->id();
            $table->string('event_key')->unique();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('recipient_id');
            $table->string('event', 32);
            $table->timestamp('created_at');
            $table->timestamp('delivered_at')->nullable()->index();
        });
        Schema::create('property_owner_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users');
            $table->unsignedBigInteger('responsible_agent_id');
            $table->uuid('request_id')->unique();
            $table->string('outcome', 32);
            $table->text('note');
            $table->timestamp('created_at');
            $table->index(['property_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_owner_calls');
        Schema::dropIfExists('property_call_notices');
        Schema::dropIfExists('property_call_violations');
        Schema::dropIfExists('property_call_transfers');
        Schema::dropIfExists('property_call_controls');
    }
};
