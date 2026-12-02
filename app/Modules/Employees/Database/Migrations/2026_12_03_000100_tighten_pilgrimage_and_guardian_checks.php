<?php

use App\Modules\Employees\Support\TightenedChecks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * The owner's answers of 2 Dec (D-057): no Umrah or Hajj count when the answer is «لا» (the earlier Umrah check
 * allowed it), and the guardian's national number 11 to 20 digits. Added as the checks of 1 Dec were (TightenedChecks).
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
        // The earlier forms stay in the earlier migrations' history.
    }
};
