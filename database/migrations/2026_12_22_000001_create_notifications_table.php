<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The notification center (issue #163, docs/notifications.md): Laravel's
// built-in database-channel table — one row per delivered notification,
// keyed by the recipient's morph key (no foreign key: rows are deleted
// with the account by DeleteAccount, not by the database). The standard
// stub shape, kept as-is so framework tooling and the DatabaseNotification
// model keep working untouched.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            // The standard stub's timestamps() leaves both columns
            // nullable; the center's contract promises created_at (the
            // list sorts and displays by it), and every writer is
            // Eloquent — DatabaseChannel::send() creates the row through
            // the model — which always sets it. So created_at is NOT NULL
            // here; updated_at stays nullable as in the stub.
            $table->timestamp('created_at');
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
