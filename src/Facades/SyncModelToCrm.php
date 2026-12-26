<?php

namespace Wazza\SyncModelToCrm\Facades;

use Illuminate\Support\Facades\Facade;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;

/**
 * Every call starts a new sync, so chain the calls that belong together:
 * SyncModelToCrm::setModel($user)->execute();
 *
 * @method static CrmSyncController setModel(\Illuminate\Database\Eloquent\Model|null $model = null)
 * @method static CrmSyncController setActions(array|string|null $actions = null)
 * @method static CrmSyncController throwOnFailure(bool $throw = true)
 *
 * @see CrmSyncController
 */
class SyncModelToCrm extends Facade
{
    /**
     * Resolve a new instance every time, so no state leaks from one sync into the next.
     *
     * @var bool
     */
    protected static $cached = false;

    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor(): string
    {
        return 'sync-model-to-crm';
    }
}
