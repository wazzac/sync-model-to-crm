<?php

namespace Wazza\SyncModelToCrm\Providers;

use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Wazza\SyncModelToCrm\Console\Commands\SyncCommand;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;

class SyncModelToCrmServiceProvider extends BaseServiceProvider
{
    /**
     * Bootstrap services.
     * Allows us to run: // php artisan vendor:publish --tag=sync-modeltocrm-config
     */
    public function boot(): void
    {
        // Publish required config files
        $this->publishes([
            $this->configPath() => config_path('sync_modeltocrm.php'),
        ], 'sync-modeltocrm-config');

        // Publish migration files
        $this->publishes([
            $this->dbMigrationsPath() => database_path('migrations')
        ], 'sync-modeltocrm-migrations');

        // Load the migrations
        $this->loadMigrationsFrom($this->dbMigrationsPath());

        // Register the commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncCommand::class,
            ]);
        }
    }

    /**
     * Register services.
     */
    public function register(): void
    {
        // Merge the default config path
        $this->mergeConfigFrom(
            $this->configPath(),
            'sync_modeltocrm'
        );

        // Not a singleton: the controller holds the model and actions of a single sync,
        // which must not leak into the next one (e.g. in queue workers or Octane).
        $this->app->bind(CrmSyncController::class, function () {
            return new CrmSyncController();
        });

        // Used by the facade
        $this->app->bind('sync-model-to-crm', CrmSyncController::class);
    }

    /**
     * Set the config path
     *
     * @return string
     */
    private function configPath(): string
    {
        return __DIR__ . '/../../config/sync_modeltocrm.php';
    }

    /**
     * Set the db migration path
     *
     * @return string
     */
    private function dbMigrationsPath(): string
    {
        return __DIR__ . '/../../database/migrations';
    }
}
