<?php

namespace Wazza\SyncModelToCrm\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;
use Wazza\SyncModelToCrm\Jobs\SyncModelToCrmJob;

class SyncCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sync-modeltocrm:sync
        {model : The model class, e.g. "App\Models\User" or User}
        {--id=* : Only sync these primary keys}
        {--environment=* : Only sync to these environments}
        {--provider=* : Only sync to these providers}
        {--without-associations : Skip the associations}
        {--queue : Dispatch a queued job for every record}
        {--chunk=100 : The number of records to load at a time}';

    /**
     * @var string
     */
    protected $description = 'Create or update the CRM records of existing models';

    public function handle(): int
    {
        if (!config('sync_modeltocrm.enabled', true)) {
            $this->warn('CRM syncing is disabled (SYNC_MODEL_TO_CRM_ENABLED).');
            return self::FAILURE;
        }

        // --------------------------------------------------------------
        // validate the input
        $class = ltrim((string) $this->argument('model'), '\\');
        if (!class_exists($class) && class_exists('App\\Models\\' . $class)) {
            $class = 'App\\Models\\' . $class;
        }
        if (!is_subclass_of($class, Model::class)) {
            $this->error('`' . $class . '` is not an Eloquent model.');
            return self::FAILURE;
        }

        /** @var Model $model */
        $model = new $class();
        if (empty($model->syncModelCrmPropertyMapping)) {
            $this->error('`' . $class . '` has no `$syncModelCrmPropertyMapping`.');
            return self::FAILURE;
        }

        $chunk = (int) $this->option('chunk');
        if ($chunk < 1) {
            $this->error('The --chunk option must be 1 or higher.');
            return self::FAILURE;
        }

        // --------------------------------------------------------------
        // sync the records
        $ids = $this->option('id');
        $associations = !$this->option('without-associations');
        $environments = $this->option('environment') ?: null;
        $providers = $this->option('provider') ?: null;

        // anything the model doesn't use would be skipped without an error
        $controller = app(CrmSyncController::class)->setModel($model);
        foreach (['environment' => $controller->getEnvironments(), 'provider' => $controller->getProviders()] as $option => $available) {
            if ($unknown = array_diff($this->option($option), $available)) {
                $this->error('`' . $class . '` does not sync to ' . $option . ' `' . implode('`, `', $unknown) . '`. Available: ' . (implode(', ', $available) ?: 'none') . '.');
                return self::FAILURE;
            }
        }

        $synced = 0;
        $failed = 0;

        $records = $class::query()
            ->when($ids, fn ($query) => $query->whereKey($ids))
            ->lazyById($chunk, $model->getKeyName());

        foreach ($records as $record) {
            if ($this->option('queue')) {
                SyncModelToCrmJob::dispatch($record, null, $associations, $environments, $providers);
                $synced++;
                continue;
            }

            try {
                app(CrmSyncController::class)
                    ->setModel($record)
                    ->throwOnFailure()
                    ->execute($associations, $environments, $providers);
                $synced++;
            } catch (CrmApiException $e) {
                $failed++;
                $this->error('[' . $record->getKey() . '] ' . $e->getMessage());
            }
        }

        // --------------------------------------------------------------
        // report
        $this->info($synced . ' record(s) ' . ($this->option('queue') ? 'queued' : 'synced') . ', ' . $failed . ' failed.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
