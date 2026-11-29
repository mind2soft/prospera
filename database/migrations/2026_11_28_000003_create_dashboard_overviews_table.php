<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_overviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('financial_profile_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('revision')->default(1);
            $table->string('period', 2);
            $table->json('widgets');
            $table->timestamps();
            $table->unique(['user_id', 'financial_profile_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_overviews');
    }
};
