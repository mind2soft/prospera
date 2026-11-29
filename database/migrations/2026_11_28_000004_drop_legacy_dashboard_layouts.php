<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // These tables contain only obsolete dashboard settings and revisions.
        Schema::dropIfExists('dashboard_widgets');
        Schema::dropIfExists('dashboard_layouts');
    }

    public function down(): void
    {
        // Rollback restores the legacy schema, not the obsolete settings.
        (require __DIR__.'/2026_11_10_000001_create_dashboard_widgets_table.php')->up();
        (require __DIR__.'/2026_11_15_000001_create_dashboard_layouts_table.php')->up();
    }
};
