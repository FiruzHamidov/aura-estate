<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_photo_fingerprints', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id')->index();
            $table->unsignedBigInteger('property_photo_id')->unique();
            $table->char('source_key', 64);
            $table->char('sha256', 64)->index();
            $table->char('phash', 16)->index();
            $table->char('dhash', 16)->index();
            for ($i = 0; $i < 4; $i++) {
                $table->unsignedSmallInteger('band_'.$i)->index();
            }
            $table->string('image_type', 32)->default('unknown');
            $table->boolean('is_common_image')->default(false);
            $table->timestamp('external_review_allowed_at')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->string('algorithm_version', 24);
            $table->timestamp('processed_at');
        });
        Schema::create('property_duplicate_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id')->index();
            $table->unsignedBigInteger('moderation_case_id')->nullable()->index();
            $table->string('mode', 12);
            $table->string('status', 24)->index();
            $table->char('input_hash', 64);
            $table->string('algorithm_version', 24);
            $table->string('decision', 32)->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->json('evidence')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['property_id', 'mode', 'id']);
        });
        Schema::create('property_duplicate_ai_reviews', function (Blueprint $table) {
            $table->id();
            $table->char('pair_key', 64)->unique();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('candidate_property_id');
            $table->string('model', 100);
            $table->json('photo_ids');
            $table->string('status', 24);
            $table->json('result')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->unsignedInteger('reserved_cents');
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
        if (! Schema::hasColumn('roles', 'permissions')) {
            return;
        }
        DB::transaction(function () {
            foreach (DB::table('roles')->whereNotNull('permissions')->lockForUpdate()->get() as $role) {
                $before = json_decode($role->permissions, true);
                $after = $before;
                if (in_array('properties.edit', $before, true) || in_array('properties.moderate', $before, true)) {
                    $after[] = 'properties.duplicates.view';
                    $after[] = 'properties.duplicates.appeal';
                }
                if (in_array($role->slug, ['admin', 'superadmin'], true) && in_array('properties.moderate', $before, true)) {
                    foreach (['resolve', 'override', 'merge', 'manage_settings'] as $key) {
                        $after[] = 'properties.duplicates.'.$key;
                    }
                }
                $after = array_values(array_unique($after));
                if ($before === $after) {
                    continue;
                }
                $version = $role->permissions_version + 1;
                DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($after), 'permissions_version' => $version, 'updated_at' => now()]);
                DB::table('role_permission_audits')->insert(['role_id' => $role->id, 'actor_id' => null, 'role_name' => $role->name, 'before' => json_encode($before), 'after' => json_encode($after), 'version' => $version, 'created_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // Retain the role audit trail and any later permission changes.
        Schema::dropIfExists('property_duplicate_ai_reviews');
        Schema::dropIfExists('property_duplicate_checks');
        Schema::dropIfExists('property_photo_fingerprints');
    }
};
