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
        Schema::table('identity_responsibilities', function (Blueprint $table): void {
            $table->json('scope')->nullable();
            $table->json('constraints')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('identity_responsibility_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('responsibility_id')->nullable()->constrained('identity_responsibilities')->nullOnDelete();
            $table->foreignId('assignment_id')->nullable()->constrained('identity_membership_responsibilities')->nullOnDelete();
            $table->string('event_key', 100);
            $table->json('details')->nullable();
            $table->string('request_id', 100)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['tenant_id', 'event_key']);
        });

        $permissions = [
            'catalog.product.view', 'catalog.product.content.update', 'catalog.product.seo.update',
            'content.publish', 'inventory.stock.view', 'inventory.stock.record', 'inventory.stock.adjust',
            'logistics.shipment.prepare', 'logistics.shipment.dispatch', 'orders.view',
            'orders.refund.request', 'orders.refund.approve', 'customer.support.view',
            'customer.support.reply',
        ];

        foreach ($permissions as $key) {
            $separator = strrpos($key, '.');
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                [
                    'resource' => substr($key, 0, $separator),
                    'action' => substr($key, $separator + 1),
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_responsibility_audit_events');

        Schema::table('identity_responsibilities', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('updated_by_user_id');
            $table->dropColumn(['scope', 'constraints', 'version']);
        });
    }
};
