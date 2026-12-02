<?php

namespace App\Modules\Employees\Console;

use App\Modules\Employees\Support\FieldCatalogue;
use App\Modules\Employees\Support\TightenedChecks;
use Illuminate\Console\Command;

/** Adds the owner's tightened checks (D-056) where no file breaks them, and lists the files that do. */
class TightenChecksCommand extends Command
{
    protected $signature = 'employees:tighten-checks';

    protected $description = 'Add the owner\'s tightened checks (numbers, height, pilgrimage counts), listing the files that break them';

    public function handle(): int
    {
        $waiting = TightenedChecks::apply();

        if ($waiting === []) {
            $this->info('Every tightened check is in place.');

            return self::SUCCESS;
        }

        foreach ($waiting as $check => $files) {
            $field = TightenedChecks::CHECKS[$check][1];
            $this->warn("{$check} waits: ".count($files).' files break it. Correct «'.FieldCatalogue::get($field)['label'].'» in each, then run this again.');
            $this->table(['الرقم الذاتي', FieldCatalogue::get($field)['label'], 'id'], array_map(fn ($f) => [$f['personal_number'], $f['value'], $f['id']], $files));
        }

        return self::FAILURE;
    }
}
