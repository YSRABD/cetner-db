<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\Support\AuditSeals;
use Illuminate\Console\Command;

/** Seals the audit events written since the last seal (D-057). Scheduled every minute (routes/console.php). */
class SealAuditCommand extends Command
{
    protected $signature = 'audit:seal';

    protected $description = 'Seal the audit events not yet sealed, chained to the last seal';

    public function handle(): int
    {
        $made = AuditSeals::seal();

        if ($made > 0) {
            $this->info("{$made} seal(s) made.");
        }

        return self::SUCCESS;
    }
}
