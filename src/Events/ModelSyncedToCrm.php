<?php

namespace Wazza\SyncModelToCrm\Events;

use Illuminate\Database\Eloquent\Model;

/**
 * Fired after a model was synced to one provider environment without errors.
 */
class ModelSyncedToCrm
{
    /**
     * @param Model $model
     * @param string $provider e.g. `hubspot`
     * @param string $environment e.g. `production`
     * @param string|null $action What was done: create, update, delete, restore or null when nothing applied
     * @param string|null $crmObjectId The CRM record id. `null` if there is no (longer a) CRM record
     */
    public function __construct(
        public readonly Model $model,
        public readonly string $provider,
        public readonly string $environment,
        public readonly ?string $action = null,
        public readonly ?string $crmObjectId = null
    ) {
    }
}
