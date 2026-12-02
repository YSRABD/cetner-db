<?php

use App\Modules\Employees\Support\TightenedChecks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * The national number (11 to 20 digits), «رقم القيد» (1 to 10 digits) and the height (30 to 300 cm), as the owner
 * tightened them in the table's first migration (D-056), on servers migrated before. A check that stored files break
 * waits for them to be corrected (`php artisan employees:tighten-checks`), so the start-up never stops on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (TightenedChecks::apply() as $check => $files) {
            Log::warning('employees.check_waiting', ['check' => $check, 'files' => count($files)]);
            echo "  {$check}: ".count($files)." files break it; correct them, then run php artisan employees:tighten-checks\n";
        }
    }

    public function down(): void
    {
        // The earlier forms stay in the first migration's history; nothing to undo on a table that now holds them.
    }
};
