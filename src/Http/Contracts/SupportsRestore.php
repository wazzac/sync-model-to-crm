<?php

namespace Wazza\SyncModelToCrm\Http\Contracts;

/**
 * Optional contract for CRM providers that can reactivate a soft deleted record.
 * Providers that don't implement it get a normal `update()` when a model is restored.
 */
interface SupportsRestore
{
    /**
     * Update the loaded CRM record and apply the model's active rules (`$syncModelCrmActiveRules`)
     *
     * @return self
     */
    public function restore(): self;
}
