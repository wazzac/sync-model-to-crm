<?php

namespace Wazza\SyncModelToCrm\Traits;

use Wazza\SyncModelToCrm\Helpers\CrmSyncDispatcher;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;

/**
 * Include this trait in your model to automatically sync deletes and restores to the CRM.
 *
 * - Soft delete: applies the `soft_delete` rules of `$syncModelCrmDeleteRules` to the CRM record.
 * - Hard delete: archives the CRM record, but only if its `hard_delete` rule is `true`.
 * - Restore: updates the CRM record and applies `$syncModelCrmActiveRules`.
 *
 * Can be combined with `ShouldSyncToCrmOnSave` and `HasCrmSync`.
 */
trait ShouldSyncToCrmOnDelete
{
    /**
     * Boot the trait and add the event listeners.
     *
     * @return void
     */
    public static function bootShouldSyncToCrmOnDelete(): void
    {
        static::deleted(function ($model) {
            CrmSyncDispatcher::dispatch($model, CrmSyncController::EXEC_ACTION_DELETE);
        });

        // only models with SoftDeletes can be restored
        if (method_exists(static::class, 'restored')) {
            static::restored(function ($model) {
                CrmSyncDispatcher::dispatch($model, CrmSyncController::EXEC_ACTION_RESTORE);
            });
        }
    }
}
