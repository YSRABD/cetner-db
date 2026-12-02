<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Discovers each module under app/Modules/*: its migrations, its routes.php and its console commands (D-001).
 *
 * Laravel sorts migrations from every module by file name, so a migration that references another module's
 * table must carry a later timestamp than the migration that creates it.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        foreach ($this->modules() as $name => $path) {
            if (is_dir($path.'/Database/Migrations')) {
                $this->loadMigrationsFrom($path.'/Database/Migrations');
            }

            if (is_file($path.'/routes.php')) {
                // Every route is throttled (D-057): the login's, the device's and the server's own limits come on top.
                Route::prefix('api/v1/staff')
                    ->middleware(['api', 'throttle:staff-api'])
                    ->group($path.'/routes.php');
            }

            if ($this->app->runningInConsole() && is_dir($path.'/Console')) {
                $this->commands($this->commandsOf($name, $path.'/Console'));
            }
        }
    }

    /**
     * The modules this server runs, as the public server endpoint names them (feedback items 5 and 6): a client
     * offers a module's screens only where the module is here.
     *
     * @return list<string> lower case, e.g. `employees`, `imports`
     */
    public static function names(): array
    {
        return array_map('strtolower', array_keys(self::discover()));
    }

    /**
     * @return array<string, string> module name => absolute path
     */
    private function modules(): array
    {
        return self::discover();
    }

    /**
     * @return array<string, string> module name => absolute path
     */
    private static function discover(): array
    {
        $modules = [];

        foreach (glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [] as $path) {
            $modules[basename($path)] = $path;
        }

        ksort($modules);

        return $modules;
    }

    /**
     * @return list<class-string>
     */
    private function commandsOf(string $module, string $directory): array
    {
        $commands = [];

        foreach (glob($directory.'/*Command.php') ?: [] as $file) {
            $commands[] = 'App\\Modules\\'.$module.'\\Console\\'.basename($file, '.php');
        }

        return $commands;
    }
}
