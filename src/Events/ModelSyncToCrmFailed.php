<?php

namespace Wazza\SyncModelToCrm\Events;

use Illuminate\Database\Eloquent\Model;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;

/**
 * Fired when the CRM rejected, or didn't answer, a request while syncing a model.
 */
class ModelSyncToCrmFailed
{
    public function __construct(
        public readonly Model $model,
        public readonly string $provider,
        public readonly string $environment,
        public readonly CrmApiException $exception
    ) {
    }
}
