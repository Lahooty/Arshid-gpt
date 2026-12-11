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
        // All ambiguity checks run before the first DDL or data update.
        if (DB::table('identity_responsibilities')->select('code')->groupBy('code')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException(
                'Duplicate responsibility codes exist across legacy tenants. '
                .'No responsibility, assignment, or audit records were changed.',
            );
        }

        $unmappedAudit = DB::table('identity_responsibility_audit_events as e')
            ->join('identity_membership_responsibilities as mr', 'mr.id', '=', 'e.assignment_id')
            ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
            ->leftJoin('identity_user_responsibilities as ur', function ($join): void {
                $join->on('ur.user_id', '=', 'm.user_id')
                    ->on('ur.responsibility_id', '=', 'mr.responsibility_id');
            })
            ->whereNotNull('e.assignment_id')
            ->whereNull('ur.id')
            ->exists();
        if ($unmappedAudit) {
            throw new RuntimeException(
                'Some responsibility audit events cannot be linked to a direct user assignment. '
                .'No audit links or history were changed.',
            );
        }

        if (! Schema::hasColumn('identity_user_responsibilities', 'rejected_by_user_id')) {
            Schema::table('identity_user_responsibilities', function (Blueprint $table): void {
                $table->foreignId('rejected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('rejected_at')->nullable();
            });
        }

        DB::table('identity_membership_responsibilities as mr')
            ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
            ->whereNotNull('mr.rejected_by_user_id')
            ->select(['m.user_id', 'mr.responsibility_id', 'mr.rejected_by_user_id', 'mr.rejected_at'])
            ->get()
            ->each(function (object $row): void {
                DB::table('identity_user_responsibilities')
                    ->where('user_id', $row->user_id)
                    ->where('responsibility_id', $row->responsibility_id)
                    ->update(['rejected_by_user_id' => $row->rejected_by_user_id, 'rejected_at' => $row->rejected_at]);
            });

        Schema::table('identity_responsibility_audit_events', function (Blueprint $table): void {
            $table->dropForeign(['assignment_id']);
        });

        DB::table('identity_responsibility_audit_events')->whereNotNull('assignment_id')->orderBy('id')->get(['id', 'assignment_id'])
            ->each(function (object $event): void {
                $legacy = DB::table('identity_membership_responsibilities as mr')
                    ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
                    ->where('mr.id', $event->assignment_id)->first(['m.user_id', 'mr.responsibility_id']);
                $directId = $legacy === null ? null : DB::table('identity_user_responsibilities')
                    ->where('user_id', $legacy->user_id)->where('responsibility_id', $legacy->responsibility_id)->value('id');
                DB::table('identity_responsibility_audit_events')->where('id', $event->id)->update(['assignment_id' => $directId]);
            });

        Schema::table('identity_responsibilities', function (Blueprint $table): void {
            $table->dropUnique('identity_responsibilities_tenant_id_code_unique');
            $table->dropIndex('identity_responsibilities_tenant_id_status_index');
            $table->dropColumn('tenant_id');
            $table->unique('code');
            $table->index('status');
        });

        Schema::table('identity_responsibility_audit_events', function (Blueprint $table): void {
            $table->dropIndex('identity_responsibility_audit_events_tenant_id_occurred_at_index');
            $table->dropIndex('identity_responsibility_audit_events_tenant_id_event_key_index');
            $table->dropColumn('tenant_id');
            $table->foreign('assignment_id')->references('id')->on('identity_user_responsibilities')->nullOnDelete();
            $table->index('occurred_at');
            $table->index('event_key');
        });
    }

    public function down(): void
    {
        Schema::table('identity_user_responsibilities', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rejected_by_user_id');
            $table->dropColumn('rejected_at');
        });

        Schema::table('identity_responsibility_audit_events', function (Blueprint $table): void {
            $table->dropForeign(['assignment_id']);
        });

        DB::table('identity_responsibility_audit_events')->whereNotNull('assignment_id')->orderBy('id')->get(['id', 'assignment_id'])
            ->each(function (object $event): void {
                $direct = DB::table('identity_user_responsibilities')->where('id', $event->assignment_id)->first(['user_id', 'responsibility_id']);
                $legacyId = $direct === null ? null : DB::table('identity_membership_responsibilities as mr')
                    ->join('identity_memberships as m', 'm.id', '=', 'mr.membership_id')
                    ->where('m.user_id', $direct->user_id)->where('mr.responsibility_id', $direct->responsibility_id)->value('mr.id');
                DB::table('identity_responsibility_audit_events')->where('id', $event->id)->update(['assignment_id' => $legacyId]);
            });

        Schema::table('identity_responsibilities', function (Blueprint $table): void {
            $table->dropUnique('identity_responsibilities_code_unique');
            $table->dropIndex('identity_responsibilities_status_index');
            $table->string('tenant_id', 100)->default('legacy-site');
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::table('identity_responsibility_audit_events', function (Blueprint $table): void {
            $table->dropIndex('identity_responsibility_audit_events_occurred_at_index');
            $table->dropIndex('identity_responsibility_audit_events_event_key_index');
            $table->string('tenant_id', 100)->default('legacy-site');
            $table->foreign('assignment_id')->references('id')->on('identity_membership_responsibilities')->nullOnDelete();
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['tenant_id', 'event_key']);
        });
    }
};
