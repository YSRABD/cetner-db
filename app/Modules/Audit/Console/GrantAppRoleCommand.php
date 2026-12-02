<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\Support\DatabaseRoles;
use Illuminate\Console\Command;

/** Gives the running application its own, narrower database role (D-057). Run as the owner, after the migrations. */
class GrantAppRoleCommand extends Command
{
    protected $signature = 'db:grant-app-role';

    protected $description = 'Create or update the application database role (DB_APP_USERNAME, DB_APP_PASSWORD) with its rights';

    public function handle(): int
    {
        $role = (string) config('hr.db_app_username');
        $password = (string) config('hr.db_app_password');

        if ($role === '' || $password === '') {
            $this->error('Set DB_APP_USERNAME and DB_APP_PASSWORD.');

            return self::FAILURE;
        }

        DatabaseRoles::grant($role, $password);
        $this->info("The role {$role} reads and writes rows; it cannot change the schema or the history.");

        return self::SUCCESS;
    }
}
