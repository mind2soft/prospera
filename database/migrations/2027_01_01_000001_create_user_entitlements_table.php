<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Operator-granted entitlements (issue #148). Each row grants a
        // plan key from the config/tiers.php catalog to a user; the
        // entitlement gate (User::hasEntitlement()) intersects the plan a
        // feature ships on with the user's active grants — a grant is
        // active while it is neither revoked (revoked_at) nor expired
        // (expires_at). Revocations are recorded, never deleted, so who
        // took what away stays auditable; rows follow the user on deletion.
        Schema::create('user_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('plan');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_by')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'plan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_entitlements');
    }
};
