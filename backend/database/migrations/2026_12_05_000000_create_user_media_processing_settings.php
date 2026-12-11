<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_media_processing_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->json('configuration');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('user_media_processing_setting_events', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->json('before_configuration')->nullable();
            $table->json('after_configuration');
            $table->string('request_id', 100)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
        });

        foreach (DB::table('site_media_processing_settings')->get() as $row) {
            DB::table('user_media_processing_settings')->insertOrIgnore([
                'tenant_id' => $row->tenant_id,
                'configuration' => $row->configuration,
                'revision' => 0,
                'updated_by_user_id' => $row->updated_by_user_id,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_media_processing_setting_events');
        Schema::dropIfExists('user_media_processing_settings');
    }
};
