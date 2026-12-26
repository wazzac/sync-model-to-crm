<?php

namespace Wazza\SyncModelToCrm\Helpers;

use Illuminate\Database\Eloquent\Model;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;
use Wazza\SyncModelToCrm\Jobs\SyncModelToCrmJob;

/**
 * Runs the automatic syncs started by the model traits, either right away or on the queue.
 */
class CrmSyncDispatcher
{
    /**
     * @param Model $model
     * @param array|string|null $actions `null` for a patch (create or update)
     * @param bool $associations
     * @return void
     */
    public static function dispatch(Model $model, array|string|null $actions = null, bool $associations = false): void
    {
        if (!config('sync_modeltocrm.enabled', true)) {
            return;
        }

        // a hard deleted model can't be loaded by a queue worker any more, so it always syncs right away
        if (config('sync_modeltocrm.queue.enabled', false) && $model->exists) {
            SyncModelToCrmJob::dispatch($model, $actions, $associations);
            return;
        }

        $sync = fn () => app(CrmSyncController::class)
            ->setActions($actions)
            ->setModel($model)
            ->execute($associations);

        // a delete that's rolled back must not reach the CRM. Without a transaction this runs right away.
        if (!$model->exists || in_array(CrmSyncController::EXEC_ACTION_DELETE, (array) $actions, true)) {
            $model->getConnection()->afterCommit($sync);
            return;
        }

        $sync();
    }
}
