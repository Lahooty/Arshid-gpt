<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Remove the placeholder reservation first so the existing class-manager
        // row can move to 1290 without violating the (namespace, code) unique key.
        DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->where('code', '1290')
            ->where('category', 'reserved_code')
            ->delete();

        DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->where('code', '1300')
            ->update([
                'code' => '1290',
                'updated_at' => now(),
            ]);

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'group_code') && Schema::hasColumn('users', 'sid')) {
            $changedAt = now();

            DB::table('users')
                ->where('group_code', '1300')
                ->orderBy('id')
                ->get(['id', 'username', 'created_at'])
                ->each(function (object $user) use ($changedAt): void {
                    $createdAt = $user->created_at === null
                        ? $changedAt
                        : \Illuminate\Support\Carbon::parse($user->created_at);
                    $username = (string) $user->username;
                    $sid = $username.$createdAt->format('Ymd').'1290'.$changedAt->format('Hi');

                    DB::table('users')->where('id', $user->id)->update([
                        'group_code' => '1290',
                        'sid' => $sid,
                        'updated_at' => $changedAt,
                    ]);
                });
        }

        $template = DB::table('identity_code_catalog')
            ->where('namespace', 'responsibility_template')
            ->where('code', 'class-manager')
            ->first();

        if ($template !== null) {
            $metadata = json_decode((string) $template->metadata, true, flags: JSON_THROW_ON_ERROR);
            $metadata['group_code'] = '1290';
            $metadata['group_mapping'] = 'mapped to group code';

            DB::table('identity_code_catalog')
                ->where('id', $template->id)
                ->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        }

        foreach (['content-publisher' => '1070', 'warehouse-manager' => '1040', 'refund-reviewer' => '1030'] as $templateCode => $groupCode) {
            $workTemplate = DB::table('identity_code_catalog')
                ->where('namespace', 'responsibility_template')
                ->where('code', $templateCode)
                ->first();

            if ($workTemplate === null) {
                continue;
            }

            $metadata = json_decode((string) $workTemplate->metadata, true, flags: JSON_THROW_ON_ERROR);
            $metadata['group_code'] = $groupCode;
            $metadata['group_mapping'] = 'mapped to group code';

            DB::table('identity_code_catalog')
                ->where('id', $workTemplate->id)
                ->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->where('code', '1290')
            ->update([
                'code' => '1300',
                'updated_at' => now(),
            ]);

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'group_code') && Schema::hasColumn('users', 'sid')) {
            $changedAt = now();

            DB::table('users')
                ->where('group_code', '1290')
                ->orderBy('id')
                ->get(['id', 'username', 'created_at'])
                ->each(function (object $user) use ($changedAt): void {
                    $createdAt = $user->created_at === null
                        ? $changedAt
                        : \Illuminate\Support\Carbon::parse($user->created_at);
                    $username = (string) $user->username;
                    $sid = $username.$createdAt->format('Ymd').'1300'.$changedAt->format('Hi');

                    DB::table('users')->where('id', $user->id)->update([
                        'group_code' => '1300',
                        'sid' => $sid,
                        'updated_at' => $changedAt,
                    ]);
                });
        }

        $template = DB::table('identity_code_catalog')
            ->where('namespace', 'responsibility_template')
            ->where('code', 'class-manager')
            ->first();

        if ($template !== null) {
            $metadata = json_decode((string) $template->metadata, true, flags: JSON_THROW_ON_ERROR);
            $metadata['group_code'] = '1300';

            DB::table('identity_code_catalog')
                ->where('id', $template->id)
                ->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        }

        foreach (['content-publisher', 'warehouse-manager', 'refund-reviewer'] as $templateCode) {
            $workTemplate = DB::table('identity_code_catalog')
                ->where('namespace', 'responsibility_template')
                ->where('code', $templateCode)
                ->first();

            if ($workTemplate === null) {
                continue;
            }

            $metadata = json_decode((string) $workTemplate->metadata, true, flags: JSON_THROW_ON_ERROR);
            $metadata['group_code'] = null;
            $metadata['group_mapping'] = 'none; work-specific template';

            DB::table('identity_code_catalog')
                ->where('id', $workTemplate->id)
                ->update([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        }

        DB::table('identity_code_catalog')->insert([
            'namespace' => 'group',
            'code' => '1290',
            'label' => 'Reserved — Unassigned',
            'category' => 'reserved_code',
            'description' => 'Intentionally reserved; do not assign until its business meaning is approved.',
            'status' => 'reserved',
            'is_system' => true,
            'is_assignable' => false,
            'metadata' => json_encode(['pattern' => '4-digit numeric code', 'source' => 'GroupCode'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
