<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advertising_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('target_minor')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('advertising_payments', function (Blueprint $table) {
            $table->dropColumn('target_minor');
        });
    }
};
