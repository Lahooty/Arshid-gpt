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
        Schema::create('identity_site_type_migrations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->index();
            $table->string('from_type', 30);
            $table->string('target_type', 30);
            $table->string('status', 20)->default('running')->index();
            $table->string('active_lock', 100)->nullable()->unique();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('last_user_id')->default(0);
            $table->unsignedInteger('total_members')->default(0);
            $table->unsignedInteger('processed_members')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamps();
        });

        DB::table('identity_code_catalog')->updateOrInsert(
            ['namespace' => 'group', 'code' => '1300'],
            [
                'label' => 'General Site Member',
                'category' => 'common_group',
                'description' => 'Low-privilege workspace for ordinary registered site members across all six site types; also the fallback for members whose previous group is unavailable after a confirmed migration.',
                'status' => 'active',
                'is_system' => true,
                'is_assignable' => true,
                'metadata' => json_encode(['pattern' => '4-digit numeric code', 'source' => 'GroupCode'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_site_type_migrations');
        DB::table('identity_code_catalog')->where('namespace', 'group')->where('code', '1300')->delete();
    }
};
