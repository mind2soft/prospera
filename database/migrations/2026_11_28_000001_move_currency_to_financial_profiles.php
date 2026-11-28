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
        Schema::table('financial_profiles', function (Blueprint $table): void {
            $table->string('currency', 3)->default('USD');
        });

        // SQL metadata only: no Eloquent casts, key loads or amount rewrites.
        // Keep legacy codes as stored, including ones outside today's picker.
        DB::table('financial_profiles')->update(['currency' => DB::raw(<<<'SQL'
            COALESCE(
                (SELECT currency FROM budgets WHERE budgets.profile_id = financial_profiles.id
                    AND published_at IS NOT NULL ORDER BY published_at DESC, id DESC LIMIT 1),
                (SELECT currency FROM budgets WHERE budgets.profile_id = financial_profiles.id
                    ORDER BY created_at DESC, id DESC LIMIT 1),
                (SELECT CASE WHEN users.locale = 'fr' THEN 'EUR' ELSE 'USD' END
                    FROM financial_profile_user JOIN users ON users.id = financial_profile_user.user_id
                    WHERE financial_profile_user.profile_id = financial_profiles.id AND is_owner
                    ORDER BY users.id LIMIT 1),
                'USD'
            )
            SQL)]);

        Schema::table('budgets', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table): void {
            $table->string('currency', 3)->default('USD');
        });

        // On rollback every budget keeps the profile denomination; historical
        // disagreements are intentionally not recoverable from the new schema.
        DB::table('budgets')->update(['currency' => DB::raw(
            '(SELECT currency FROM financial_profiles WHERE financial_profiles.id = budgets.profile_id)',
        )]);

        Schema::table('financial_profiles', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }
};
