<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Personal API keys (issue #148). Only the SHA-256 hash of the key
        // is stored — never plaintext, never reversible — next to a short
        // non-secret prefix segment for display and support lookups
        // (GitHub/Stripe pattern); the full key is shown exactly once at
        // creation. Scopes carry the frozen eight-value vocabulary
        // (App\Api\ApiScope). last_used_at is throttled by the model, not
        // the database. Rows follow the user on deletion.
        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->json('scopes');
            $table->string('key_hash', 64)->unique();
            $table->string('prefix', 20);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
    }
};
