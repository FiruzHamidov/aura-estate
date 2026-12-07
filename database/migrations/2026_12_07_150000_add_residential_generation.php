<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_buildings', function (Blueprint $t) {
            $t->unsignedBigInteger('inventory_revision')->default(1);
            $t->uuid('draft_request_key')->nullable();
            $t->unique(['created_by', 'draft_request_key'], 'residential_draft_request');
        });
        Schema::table('building_floor_plans', function (Blueprint $t) {
            $t->string('region_binding', 20)->default('unit');
            $t->json('position_regions')->nullable();
        });
        Schema::create('residential_floor_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('new_building_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->string('name', 100);
            $t->unsignedInteger('schema_version')->default(1);
            $t->unsignedInteger('version')->default(1);
            $t->json('positions');
            $t->timestamps();
        });
        Schema::create('residential_generation_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('new_building_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->uuid('request_key');
            $t->string('request_hash', 64);
            $t->string('status', 20);
            $t->unsignedInteger('schema_version')->default(1);
            foreach (['source', 'resolved_rows', 'report', 'counts', 'dependency_versions'] as $column) {
                $t->json($column);
            }
            $t->json('result')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
            $t->unique(['new_building_id', 'actor_id', 'request_key'], 'residential_generation_request');
            $t->index(['new_building_id', 'actor_id', 'created_at'], 'residential_generation_history');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve residential generation receipts and inventory; disable the UI to roll back.');
    }
};
