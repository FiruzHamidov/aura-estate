<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            // Null preserves historical records whose deposit was never explicitly confirmed.
            $table->boolean('deposit_confirmed')->nullable();
            $table->decimal('rental_security_amount', 15, 2)->nullable();
        });
        Schema::create('property_deposit_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id')->index();
            $table->unsignedBigInteger('property_log_id');
            $table->string('event', 24);
            $table->unsignedBigInteger('recipient_id')->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->dateTime('received_at')->nullable();
            $table->dateTime('created_at');
            $table->unique(['property_log_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_deposit_events');
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn(['deposit_confirmed', 'rental_security_amount']));
    }
};
