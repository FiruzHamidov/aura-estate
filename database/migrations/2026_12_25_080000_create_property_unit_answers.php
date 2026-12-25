<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_unit_answers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('case_id');
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('check_id');
            $table->unsignedBigInteger('actor_id');
            $table->text('answer');
            $table->timestamp('created_at');
            $table->unique(['case_id', 'candidate_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_unit_answers');
    }
};
