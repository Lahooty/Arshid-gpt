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
        // Challenges created before identity binding cannot be safely verified or migrated.
        DB::table('identity_otp_challenges')->delete();

        Schema::table('identity_otp_challenges', function (Blueprint $table): void {
            $table->dropIndex('identity_otp_phone_created_idx');
            $table->dropColumn('phone_e164');
            $table->uuid('identity_id')->after('tenant_id');
            $table->string('purpose', 40)->default('phone_verification')->after('channel');
            $table->foreign('identity_id')
                ->references('id')
                ->on('person_login_identities')
                ->cascadeOnDelete();
            $table->index(
                ['tenant_id', 'identity_id', 'purpose', 'created_at'],
                'identity_otp_identity_purpose_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('identity_otp_challenges', function (Blueprint $table): void {
            $table->dropIndex('identity_otp_identity_purpose_idx');
            $table->dropForeign(['identity_id']);
            $table->dropColumn(['identity_id', 'purpose']);
            $table->string('phone_e164', 16)->nullable();
            $table->index(
                ['tenant_id', 'phone_e164', 'created_at'],
                'identity_otp_phone_created_idx',
            );
        });
    }
};
