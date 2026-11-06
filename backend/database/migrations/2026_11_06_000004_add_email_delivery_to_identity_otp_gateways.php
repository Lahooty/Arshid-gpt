<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('identity_otp_gateways', function (Blueprint $table): void {
            $table->boolean('email_enabled')->default(false)->after('voice_enabled');
            $table->string('email_driver', 20)->nullable()->after('email_enabled');
            $table->string('email_host', 255)->nullable()->after('email_driver');
            $table->unsignedSmallInteger('email_port')->nullable()->after('email_host');
            $table->string('email_username', 190)->nullable()->after('email_port');
            $table->text('email_credentials_ciphertext')->nullable()->after('email_username');
            $table->string('email_encryption', 20)->nullable()->after('email_credentials_ciphertext');
            $table->string('email_from_address', 190)->nullable()->after('email_encryption');
            $table->string('email_from_name', 190)->nullable()->after('email_from_address');
            $table->string('email_subject', 190)->nullable()->after('email_from_name');
            $table->text('email_template')->nullable()->after('email_subject');
        });
    }

    public function down(): void
    {
        Schema::table('identity_otp_gateways', function (Blueprint $table): void {
            $table->dropColumn([
                'email_enabled',
                'email_driver',
                'email_host',
                'email_port',
                'email_username',
                'email_credentials_ciphertext',
                'email_encryption',
                'email_from_address',
                'email_from_name',
                'email_subject',
                'email_template',
            ]);
        });
    }
};
