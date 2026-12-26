<?php

namespace Wazza\SyncModelToCrm\Traits;

use Wazza\SyncModelToCrm\Helpers\CrmSyncDispatcher;

/**
 * Include this trait in your model to enable automatic CRM synchronization on save.
 *
 * This trait listens for the saved event and triggers a CRM sync operation.
 * You do NOT need to override the save() method or manually call the sync method.
 * The sync runs right away, or on the queue when `sync_modeltocrm.queue.enabled` is on.
 *
 * Associations are only included when `sync_modeltocrm.on_save.associations` is on.
 * Add `ShouldSyncToCrmOnDelete` to also sync deletes and restores.
 *
 * IMPORTANT: You do not have to include the `HasCrmSync` in your model if you are using this trait.
 */
trait ShouldSyncToCrmOnSave
{
    /**
     * Boot the trait and add a saved event listener to trigger CRM sync.
     *
     * @return void
     */
    public static function bootShouldSyncToCrmOnSave(): void
    {
        static::saved(function ($model) {
            CrmSyncDispatcher::dispatch(
                $model,
                null,
                (bool) config('sync_modeltocrm.on_save.associations', false)
            );
        });
    }
}
