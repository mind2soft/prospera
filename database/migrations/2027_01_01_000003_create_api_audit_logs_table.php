<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The /api audit trail (issue #148): one row per request that
        // reached the API stack, failed attempts included, in metadata only
        // — no request/response bodies, no financial data, no key material
        // in any state. The class discriminator separates the frozen two
        // classes: `user_attributable` (a known key resolved — even a
        // revoked or expired one, whose hash still matches — so the request
        // is the owner's API activity) and `operator_only` (no key could be
        // attributed: a security event, never shown in a user's view).
        // Attributed rows leave with their user on account deletion (the
        // foreign key cascades); everything past the retention window is
        // purged by `api-audit:purge`. resource_ids stays empty in Phase A:
        // the endpoints that resolve them arrive with Phase B.
        Schema::create('api_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('class');
            $table->foreignId('key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('operation');
            $table->string('method', 10)->nullable();
            $table->string('route')->nullable();
            $table->json('resource_ids')->nullable();
            $table->unsignedSmallInteger('status')->nullable();
            $table->string('error_code')->nullable();
            $table->string('ip_address', 45);
            $table->timestamp('created_at')->useCurrent();

            // The owner's activity view walks (user_id, created_at); the
            // purge scans created_at.
            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_audit_logs');
    }
};
