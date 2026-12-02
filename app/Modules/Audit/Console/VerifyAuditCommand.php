<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\Notifications\AuditChainBroken;
use App\Modules\Audit\Support\AuditSeals;
use App\Modules\Audit\Support\AuditTrail;
use App\Modules\Identity\Models\StaffUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Recomputes every seal of the audit log and follows the chain (D-057). The head is written each night to the
 * `seals` log, which the server sends off it: a later copy that disagrees with an earlier one shows the chain was
 * rewritten. A broken seal, or events left unsealed, is told to every holder of `audit.view`.
 * Scheduled daily (routes/console.php).
 */
class VerifyAuditCommand extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Check every seal of the audit log against its events, and the chain between them';

    public function handle(): int
    {
        AuditSeals::seal();
        $result = AuditSeals::verify();

        Log::channel('seals')->info('audit.chain_head', [
            'seal_id' => $result['head']['id'] ?? null,
            'hash' => $result['head']['hash'] ?? null,
            'seals' => $result['seals'],
            'events' => $result['events'],
        ]);

        if ($result['broken'] === [] && $result['unsealed'] === 0) {
            $this->info("{$result['seals']} seals over {$result['events']} events: intact. Head: ".($result['head']['hash'] ?? 'none'));

            return self::SUCCESS;
        }

        Log::critical('audit.chain_check_failed', ['seal_ids' => $result['broken'], 'unsealed' => $result['unsealed']]);
        AuditTrail::record('audit.chain_check_failed', null, [
            'seal_ids' => array_slice($result['broken'], 0, AuditChainBroken::MAX_IDS),
            'broken' => count($result['broken']),
            'unsealed' => $result['unsealed'],
        ]);

        $notice = new AuditChainBroken($result['broken'], $result['unsealed'], $result['seals']);
        StaffUser::query()->where('is_active', true)->with('role')->get()
            ->filter(fn (StaffUser $user) => $user->hasPermission('audit.view'))
            ->each(fn (StaffUser $user) => $user->notify($notice));

        if ($result['broken'] !== []) {
            $this->error(count($result['broken'])." of {$result['seals']} seals do not match their events: ".implode(', ', array_slice($result['broken'], 0, 20)));
        }

        if ($result['unsealed'] > 0) {
            $this->error("{$result['unsealed']} events older than ".AuditSeals::GRACE.' are not sealed: is the scheduler running?');
        }

        return self::FAILURE;
    }
}
