<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * URL and business-profile tables are converted by
 * 2026_12_11_000002_convert_site_settings_to_single_installation.
 *
 * This migration is intentionally a no-op. Keeping the historical migration
 * entry avoids changing migration history, while preventing a second pass from
 * deleting records or attempting to rename tables that are already converted.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Conversion is centralized in migration 000002.
    }

    public function down(): void
    {
        // Migration 000002 owns the corresponding rollback.
    }
};
