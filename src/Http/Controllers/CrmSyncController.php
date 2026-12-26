<?php

namespace Wazza\SyncModelToCrm\Http\Controllers;

use Wazza\SyncModelToCrm\Http\Controllers\BaseController;
use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;
use Wazza\SyncModelToCrm\Http\Contracts\CrmControllerInterface;
use Wazza\SyncModelToCrm\Http\Contracts\SupportsRestore;
use Wazza\SyncModelToCrm\Events\ModelSyncedToCrm;
use Wazza\SyncModelToCrm\Events\ModelSyncToCrmFailed;
use Wazza\SyncModelToCrm\Exceptions\ConfigurationException;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Helpers\CrmObjectType;
use Wazza\SyncModelToCrm\Helpers\DateAttribute;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sync Class CrmSyncController
 * Example: app(CrmSyncController::class)->setModel($user)->execute();
 *
 * Despite the namespace this isn't an HTTP controller, but the service that runs a sync. It holds the
 * state of a single sync, so get a new one from the container for every model.
 *
 * @package Wazza\SyncModelToCrm\Http\Controllers
 */
class CrmSyncController extends BaseController
{
    // single execute() actions
    public const EXEC_ACTION_CREATE = 'create';
    public const EXEC_ACTION_UPDATE = 'update';
    public const EXEC_ACTION_DELETE = 'delete';
    public const EXEC_ACTION_RESTORE = 'restore';

    // how long a sync may keep the lock on an unmapped model, and how long another one waits for it
    private const LOCK_SECONDS = 300;
    private const LOCK_WAIT_SECONDS = 10;

    // set attempt actions
    private $attemptCreate = false;
    private $attemptUpdate = false;
    private $attemptDelete = false;
    private $attemptRestore = false;

    /**
     * The CRM provider environment/s to use (e.g. production, sandbox, etc.)
     * Use an array to sync to multiple environments.
     * `null` will take the default from the config file.
     *
     * @var string|array|null
     */
    private $environment = null;

    /**
     * Mapping array for local and CRM properties
     * Structure:
     *   $propertyMapping = [
     *     'provider' => [
     *         '{{local_property}}' => '{{crm_property}}',
     *         '{{local_property}}' => '{{crm_property}}',
     *      ],
     *      'hubspot' => [
     *         'name' => 'firstname',
     *         'email' => 'email',
     *       ],
     *   ];
     *
     * @var array
     */
    private $propertyMapping = [];

    /**
     * Unique filters for the CRM to locate the record if there is no internal mapping available.
     * For example, a collection of filters that would load a specific object (like a user).
     * e.g. `email` for a contact or `website` for a entity/company
     *
     * $uniqueFilters =  [
     *     'provider' => [
     *         '{{local_property}}' => '{{crm_property}}',
     *      ],
     *      'hubspot' => [
     *         'email' => 'email',
     *       ],
     *   ];
     *
     * @var array
     */
    private $uniqueFilters = [];

    /**
     * The model to sync
     *
     * @var \Illuminate\Database\Eloquent\Model
     */
    private $model;

    /**
     * This is the associated crm object and local model structure.
     * i.e. [
     *      'assocMethod'   => 'entity',
     *      'assocModel'    => \App\Models\Entity::class,
     *      'crmProvider' =>
     *      [
     *          'hubspot' => [
     *              'crmObject'     => 'company',
     *              'crmAssocSpec'  => [
     *                  [
     *                      'association_category' => HubSpotController::ASSOCIATION_CATEGORY__HUBSPOT_DEFINED,
     *                      'association_type_id' => HubSpotController::ASSOCIATION_TYPE_ID__CONTACT_TO_COMPANY_PRIMARY,
     *                  ],
     *                  [
     *                      'association_category' => HubSpotController::ASSOCIATION_CATEGORY__HUBSPOT_DEFINED,
     *                      'association_type_id' => HubSpotController::ASSOCIATION_TYPE_ID__CONTACT_TO_COMPANY,
     *                  ],
     *              ],
     *          ],
     *      ],
     *  ], [...]
     *
     * This will only work if the Model has the `syncModelCrmAssociateRules` property set.
     *
     * @var array
     */
    private $associateRules = [];

    /**
     * Throw failed CRM requests? `null` will take the default from the config file.
     *
     * @var bool|null
     */
    private $throwOnFailure = null;

    /**
     * The log identifier without the model class
     *
     * @var string
     */
    private $baseLogIdentifier;

    /**
     * Create a new CrmSyncController instance and define the log identifier (blank will create a new one)
     *
     * @param string|null $logIdentifier
     * @param array|string|null $actions - null/default to patch (insert or update)
     */
    public function __construct(?string $logIdentifier = null, array|string|null $actions = null)
    {
        // parent constructor
        parent::__construct($logIdentifier);

        // remember the identifier, because every model appends its class to it
        $this->baseLogIdentifier = $this->logger->getLogIdentifier();

        // set the actions
        $this->setActions($actions);
    }

    // --------------------------------------------------------------
    // -- setters ---------------------------------------------------
    // --------------------------------------------------------------

    /**
     * Set the actions to be executed. Replaces any actions set before.
     *
     * @param array|string|null $actions - null/default to patch (insert or update)
     * @return $this
     */
    public function setActions(array|string|null $actions = null): self
    {
        // make sure actions is an array
        if (empty($actions)) {
            $actions = [self::EXEC_ACTION_CREATE, self::EXEC_ACTION_UPDATE];
        }

        // set defined actions as per the provided array
        if (!is_array($actions)) {
            $actions = [$actions];
        }

        // start clean, then loop the actions and set the attempt actions
        $this->setAttemptAll(false);
        foreach ($actions as $action) {
            switch ($action) {
                case self::EXEC_ACTION_CREATE:
                    $this->setAttemptCreate(true);
                    break;
                case self::EXEC_ACTION_UPDATE:
                    $this->setAttemptUpdate(true);
                    break;
                case self::EXEC_ACTION_DELETE:
                    $this->setAttemptDelete(true);
                    break;
                case self::EXEC_ACTION_RESTORE:
                    $this->setAttemptRestore(true);
                    break;
                default:
                    $this->logger->errorMid('Invalid action requested `' . $action . '`.');
                    break;
            }
        }
        return $this;
    }

    /**
     * Set the environment for the CRM provider
     *
     * @param array|string|null $environment - default to config value
     * @return $this
     */
    public function setEnvironment(array|string|null $environment = null): self
    {
        $this->environment = $environment ?? config('sync_modeltocrm.api.environment');
        $this->logger->infoLow('Crm Environment: `' . (is_array($this->environment) ? json_encode($this->environment) : $this->environment) . '`');
        return $this;
    }

    /**
     * Set the property mapping for the CRM provider
     *
     * @param array $propertyMapping
     * @return $this
     */
    public function setPropertyMapping(array $propertyMapping = []): self
    {
        // set the property mappings
        $this->propertyMapping = $propertyMapping;
        // if the array is a single dimension array, then convert it into a multi-dimensional array with '{default provider}' as the key
        if (!empty($this->propertyMapping) && empty(array_filter($this->propertyMapping, 'is_array'))) {
            $this->propertyMapping = [config('sync_modeltocrm.api.provider') => $this->propertyMapping];
        }
        $this->logger->infoLow('Crm Mapping: `' . json_encode($this->propertyMapping) . '`');
        return $this;
    }

    /**
     * Set the unique filters for the CRM provider
     *
     * @param array $uniqueFilters
     * @return $this
     */
    public function setUniqueFilters(array $uniqueFilters = []): self
    {
        // set the unique filters
        $this->uniqueFilters = $uniqueFilters;
        // if the array is a single dimension array, then convert it into a multi-dimensional array with '{default provider}' as the key
        if (!empty($this->uniqueFilters) && empty(array_filter($this->uniqueFilters, 'is_array'))) {
            $this->uniqueFilters = [config('sync_modeltocrm.api.provider') => $this->uniqueFilters];
        }
        $this->logger->infoLow('Crm Unique Filters: `' . json_encode($this->uniqueFilters) . '`');
        return $this;
    }

    /**
     * Set the model to sync.
     * This Method will also set the default environment, property mapping and unique filters defined in the Model
     *
     * @param \Illuminate\Database\Eloquent\Model|null $model
     * @return $this
     */
    public function setModel(?Model $model = null)
    {
        // -- set the model
        $this->model = $model;

        // -- start without the previous model's identifier
        $this->logger->setLogIdentifier($this->baseLogIdentifier);
        if ($this->model === null) {
            $this->propertyMapping = [];
            $this->uniqueFilters = [];
            $this->associateRules = [];
            return $this;
        }

        // -- log the model set (and set the append to model type)
        $this->logger->setLogIdentifier('[' . get_class($this->model) . ']', true);
        $this->logger->infoLow('Crm Model set. Class: `' . get_class($this->model) . '`, Table: `' . $this->model->getTable() . '`.');

        // -- set the default environment, property mapping and unique filters defined in the Model
        $this->setEnvironment($model->syncModelCrmEnvironment ?? null);
        $this->setPropertyMapping($model->syncModelCrmPropertyMapping ?? []);
        $this->setUniqueFilters($model->syncModelCrmUniqueSearch ?? []);
        $this->setAssociateRules($model->syncModelCrmAssociateRules ?? []);

        // done
        return $this;
    }

    /**
     * Get the environments the model syncs to
     *
     * @return array<int, string>
     */
    public function getEnvironments(): array
    {
        return array_values(array_filter((array) $this->environment));
    }

    /**
     * Get the providers that have a property mapping
     *
     * @return array<int, string>
     */
    public function getProviders(): array
    {
        return array_map('strval', array_keys(array_filter($this->propertyMapping)));
    }

    /**
     * Set the Associated Models
     *
     * @param array $modelCrmAssociateRules
     * @return $this
     */
    public function setAssociateRules(array $modelCrmAssociateRules = [])
    {
        $this->associateRules = $modelCrmAssociateRules;
        $this->logger->infoLow('Crm Associated Model Rules set as: `' . json_encode($this->associateRules) . '`');
        return $this;
    }

    /**
     * Throw a CrmApiException when a CRM request fails, regardless of the `throw_exceptions` config
     *
     * @param bool $throw
     * @return $this
     */
    public function throwOnFailure(bool $throw = true): self
    {
        $this->throwOnFailure = $throw;
        return $this;
    }

    /**
     * Set the attempt actions for `create`
     *
     * @param bool $attemptCreate
     * @return $this
     */
    public function setAttemptCreate(bool $attemptCreate = true)
    {
        $this->attemptCreate = $attemptCreate;
        $this->logger->infoLow('Set Attempt Create: ' . ($attemptCreate ? 'true' : 'false'));
        return $this;
    }

    /**
     * Set the attempt actions for `update`
     *
     * @param bool $attemptUpdate
     * @return $this
     */
    public function setAttemptUpdate(bool $attemptUpdate = true)
    {
        $this->attemptUpdate = $attemptUpdate;
        $this->logger->infoLow('Set Attempt Update: ' . ($attemptUpdate ? 'true' : 'false'));
        return $this;
    }

    /**
     * Set the attempt actions for `delete`
     *
     * @param bool $attemptDelete
     * @return $this
     */
    public function setAttemptDelete(bool $attemptDelete = true)
    {
        $this->attemptDelete = $attemptDelete;
        $this->logger->infoLow('Set Attempt Delete: ' . ($attemptDelete ? 'true' : 'false'));
        return $this;
    }

    /**
     * Set the attempt actions for `restore`
     *
     * @param bool $attemptRestore
     * @return $this
     */
    public function setAttemptRestore(bool $attemptRestore = true)
    {
        $this->attemptRestore = $attemptRestore;
        $this->logger->infoLow('Set Attempt Restore: ' . ($attemptRestore ? 'true' : 'false'));
        return $this;
    }

    /**
     * Set the attempt actions for `patch`
     *
     * @param bool $attemptPatch
     * @return $this
     */
    public function setAttemptPatch(bool $attemptPatch = true)
    {
        $this->setAttemptCreate($attemptPatch);
        $this->setAttemptUpdate($attemptPatch);
        return $this;
    }

    /**
     * Set the attempt actions for all actions
     *
     * @param bool $attemptAll
     * @return $this
     */
    public function setAttemptAll(bool $attemptAll = true)
    {
        $this->setAttemptCreate($attemptAll);
        $this->setAttemptUpdate($attemptAll);
        $this->setAttemptDelete($attemptAll);
        $this->setAttemptRestore($attemptAll);
        return $this;
    }

    // --------------------------------------------------------------
    // -- getters ---------------------------------------------------
    // --------------------------------------------------------------

    /**
     * Get the actions to be executed
     *
     * @return array
     */
    public function getAction(): array
    {
        return [
            'create' => $this->shouldCreate(),
            'update' => $this->shouldUpdate(),
            'delete' => $this->shouldDelete(),
            'restore' => $this->shouldRestore(),
        ];
    }

    /**
     * Get the environment for the CRM provider
     *
     * @return array|string|null
     */
    public function getEnvironment()
    {
        return $this->environment;
    }

    /**
     * Get the property mapping for the CRM provider
     *
     * @return array
     */
    public function getPropertyMapping()
    {
        return $this->propertyMapping;
    }

    /**
     * Get the unique filters for the CRM provider
     *
     * @return array
     */
    public function getUniqueFilters()
    {
        return $this->uniqueFilters;
    }

    /**
     * Get the model to sync
     *
     * @return \Illuminate\Database\Eloquent\Model $model
     */
    public function getModel()
    {
        return $this->model;
    }

    /**
     * Get the Associated Models
     *
     * @return array
     */
    public function getAssociateRules(): array
    {
        return $this->associateRules;
    }

    /**
     * Get the attempt actions for `create`
     *
     * @return bool
     */
    public function shouldCreate(): bool
    {
        return $this->attemptCreate;
    }

    /**
     * Get the attempt actions for `update`
     *
     * @return bool
     */
    public function shouldUpdate(): bool
    {
        return $this->attemptUpdate;
    }

    /**
     * Get the attempt actions for `delete`
     *
     * @return bool
     */
    public function shouldDelete(): bool
    {
        return $this->attemptDelete;
    }

    /**
     * Get the attempt actions for `restore`
     *
     * @return bool
     */
    public function shouldRestore(): bool
    {
        return $this->attemptRestore;
    }

    /**
     * Get the attempt actions for `patch`
     *
     * @return bool
     */
    public function shouldPatch(): bool
    {
        return $this->shouldCreate() && $this->shouldUpdate();
    }

    /**
     * Get the attempt actions for all actions
     *
     * @return bool
     */
    public function shouldDoAll(): bool
    {
        return $this->shouldCreate() && $this->shouldUpdate() && $this->shouldDelete() && $this->shouldRestore();
    }

    /**
     * Get the attempt actions for any actions
     *
     * @return bool
     */
    public function shouldDoAny(): bool
    {
        return $this->shouldCreate() || $this->shouldUpdate() || $this->shouldDelete() || $this->shouldRestore();
    }

    /**
     * Get the attempt actions for no actions
     *
     * @return bool
     */
    public function shouldDoNone(): bool
    {
        return !$this->shouldCreate() && !$this->shouldUpdate() && !$this->shouldDelete() && !$this->shouldRestore();
    }

    // --------------------------------------------------------------
    // -- action methods --------------------------------------------
    // --------------------------------------------------------------

    /**
     * Execute the CRM sync process
     *
     * Failed CRM requests are logged and announced with the `ModelSyncToCrmFailed` event. They are only
     * thrown when `throwOnFailure()` or the `throw_exceptions` config is on, and only after all the
     * environments and providers were processed.
     *
     * @param bool $associate Should associations be processed
     * @param string|array|null $actionEnvironment This defines the environment to sync to (e.g. production, sandbox, etc.)
     * @param string|array|null $actionProvider This defines the CRM provider to sync to (e.g. hubspot, salesforce, etc.)
     * @return void
     * @throws SyncModelToCrmException
     */
    public function execute(bool $associate = false, string|array|null $actionEnvironment = null, string|array|null $actionProvider = null): void
    {
        if (!config('sync_modeltocrm.enabled', true)) {
            $this->logger->infoMid('CRM syncing is disabled. Skipping.');
            return;
        }

        $this->logger->infoMid('------------------------------------------');
        $this->logger->infoMid('----- Execute a new CRM Sync process -----');

        // --------------------------------------------------------------
        // --- validation -----------------------------------------------

        // make sure we have a model to sync
        if ($this->model === null) {
            $this->logger->errorMid('No model provided to sync.');
            throw new SyncModelToCrmException('No model provided to sync.');
        }

        // make sure the model was saved, otherwise the CRM record can't be mapped to it
        if ($this->model->getKey() === null) {
            $this->logger->errorMid('The model has no primary key. Save it before syncing.');
            return;
        }

        // make sure we have at least one action to process
        if ($this->shouldDoNone()) {
            $this->logger->errorMid('No action provided to sync.');
            return;
        }

        // check if we have property mappings to process
        if (empty($this->propertyMapping)) {
            $this->logger->errorMid('No property mappings found to be synced.');
            return;
        }

        // make sure the environment is provided
        if (empty($this->environment)) {
            $this->logger->errorMid('No environment provided to sync to.');
            return;
        }

        // --------------------------------------------------------------
        // --- process the CRM sync -------------------------------------

        $failure = null;

        // loop the crm environments and providers, and sync each one individually
        foreach ((array) $this->environment as $environment) {
            if (!$this->isRequested($environment, $actionEnvironment)) {
                $this->logger->infoLow('[' . $environment . '] Skipping environment...');
                continue;
            }

            foreach ($this->propertyMapping as $provider => $mapping) {
                if (!$this->isRequested($provider, $actionProvider)) {
                    $this->logger->infoLow('[' . $environment . '][' . $provider . '] Skipping provider...');
                    continue;
                }
                if (empty($mapping)) {
                    $this->logger->errorMid('[' . $environment . '][' . $provider . '] No property mappings found to be synced.');
                    continue;
                }

                try {
                    $this->syncToProvider($environment, $provider, $mapping, $associate);
                } catch (CrmApiException $e) {
                    // one failing environment shouldn't stop the others
                    $this->logger->errorHigh('[' . $environment . '][' . $provider . '] CRM sync failed for `' . $this->model->getTable() . '` id `' . $this->model->getKey() . '`: ' . $e->getMessage());
                    event(new ModelSyncToCrmFailed($this->model, $provider, $environment, $e));
                    $failure = $this->mostRetryable($failure, $e);
                }
            }
        }

        // done
        $this->logger->infoMid('----- CRM Sync process completed -----');

        if ($failure !== null && ($this->throwOnFailure ?? (bool) config('sync_modeltocrm.throw_exceptions', false))) {
            throw $failure;
        }
    }

    /**
     * Sync the model to one environment of one provider
     *
     * @param string $environment
     * @param string $provider
     * @param array $mapping
     * @param bool $associate
     * @return void
     * @throws SyncModelToCrmException
     */
    private function syncToProvider(string $environment, string $provider, array $mapping, bool $associate): void
    {
        $objectType = $this->resolveObjectType($this->model, $provider);
        $crmObject = $this->connectProvider(
            $provider,
            $environment,
            $this->logger->getLogIdentifier() . '[' . $environment . '][' . $provider . ']'
        );

        try {
            $crmObject->setup($this->model, $mapping);

            $process = function (?SmtcExternalKeyLookup $keyLookup) use ($crmObject, $provider, $environment, $objectType): ?string {
                // load the crm record, if it exists
                $crmObject->load(
                    $keyLookup?->ext_object_id,
                    $this->filterValues($this->model, $this->uniqueFilters[$provider] ?? [])
                );

                // process it and remember which crm record belongs to the model
                $action = $this->applyAction($crmObject);
                if ($action === self::EXEC_ACTION_DELETE && $crmObject->getCrmObjectItem() === null) {
                    // the crm record is gone, so the mapping is of no use any more
                    $keyLookup?->delete();
                } else {
                    $this->rememberCrmObject($this->model, $crmObject, $provider, $environment, $objectType, $keyLookup);
                }
                return $action;
            };

            // the associations stay outside the lock, so two syncs can never wait for each other
            $keyLookup = $this->findKeyLookup($this->model, $provider, $environment, $objectType);
            $action = !empty($keyLookup?->ext_object_id)
                ? $process($keyLookup)
                : $this->whileLocked($this->model, $provider, $environment, fn () => $process(
                    $this->findKeyLookup($this->model, $provider, $environment, $objectType)
                ));
            $crmObject->logger->infoLow('CRM record processed. Action: `' . ($action ?? 'none') . '`.');

            // process the associations, unless there is nothing (left) to associate
            if ($associate && $action !== self::EXEC_ACTION_DELETE && $crmObject->getCrmObjectItem() !== null) {
                $this->syncAssociations($crmObject, $provider, $environment);
            }

            event(new ModelSyncedToCrm(
                $this->model,
                $provider,
                $environment,
                $action,
                $this->crmObjectId($crmObject)
            ));
        } finally {
            $crmObject->disconnect();
        }
    }

    /**
     * Do what was requested, as far as it applies to the state of the model and the crm record
     *
     * @param CrmControllerInterface $crmObject
     * @return string|null The action that was processed
     */
    private function applyAction(CrmControllerInterface $crmObject): ?string
    {
        $found = $crmObject->getCrmObjectItem() !== null;
        $hardDeleted = !$this->model->exists;
        $softDeleted = method_exists($this->model, 'trashed') && $this->model->trashed();

        if (!$found) {
            if ($this->shouldCreate()) {
                $crmObject->create();
                return self::EXEC_ACTION_CREATE;
            }
            $crmObject->logger->infoMid('CRM record not found, nothing to process.');
            return null;
        }

        if ($this->shouldUpdate()) {
            $crmObject->update();
            return self::EXEC_ACTION_UPDATE;
        }

        if ($this->shouldDelete() && ($hardDeleted || $softDeleted)) {
            $crmObject->delete(!$hardDeleted);
            return self::EXEC_ACTION_DELETE;
        }

        if ($this->shouldRestore() && !$hardDeleted && !$softDeleted) {
            $crmObject instanceof SupportsRestore ? $crmObject->restore() : $crmObject->update();
            return self::EXEC_ACTION_RESTORE;
        }

        $crmObject->logger->infoMid('The requested actions do not apply to this record.');
        return null;
    }

    /**
     * Sync the associations defined in the model's `$syncModelCrmAssociateRules`
     *
     * @param CrmControllerInterface $crmObject The loaded crm record to associate from
     * @param string $provider
     * @param string $environment
     * @return void
     * @throws SyncModelToCrmException
     */
    private function syncAssociations(CrmControllerInterface $crmObject, string $provider, string $environment): void
    {
        $failure = null;
        $incomplete = [];
        $targets = [];

        // (1) find, or create, the crm record of every associated model
        foreach ($this->associateRules as $associateRule) {
            $method = $associateRule['assocMethod'] ?? null;
            $specs = $associateRule['provider'][$provider] ?? [];
            if (empty($method) || empty($specs)) {
                $this->logger->errorMid('Association skipped: `assocMethod` or the `' . $provider . '` specs are missing.');
                continue;
            }

            $associatedModel = $this->model->{$method} ?? null;
            if (!$associatedModel instanceof Model) {
                $this->logger->infoMid('Association skipped: `' . $method . '` did not return a single model.');
                continue;
            }

            $objectType = $this->resolveObjectType($associatedModel, $provider);
            try {
                $crmObjectId = $this->resolveAssociatedCrmId($associatedModel, $objectType, $provider, $environment);
            } catch (CrmApiException $e) {
                $crmObject->logger->errorHigh('Association `' . $method . '` failed: ' . $e->getMessage());
                $failure = $this->mostRetryable($failure, $e);
                $incomplete[$objectType] = true;
                continue;
            }
            if ($crmObjectId === null) {
                $incomplete[$objectType] = true;
                continue;
            }

            // `true` = associate with the provider's defaults
            $targets[] = [$objectType, $crmObjectId, is_array($specs) ? $specs : []];
        }

        // (2) associate them. Rules can share an object type (e.g. an employer and a reseller company), so
        // tell the provider which ones belong together. `null` = not all of them are known, remove nothing.
        foreach ($targets as [$objectType, $crmObjectId, $specs]) {
            $keep = isset($incomplete[$objectType])
                ? null
                : array_column(array_filter($targets, fn (array $target) => $target[0] === $objectType), 1);
            try {
                $crmObject->associate($objectType, $crmObjectId, $specs, $keep);
            } catch (CrmApiException $e) {
                $crmObject->logger->errorHigh('Association with `' . $objectType . '` failed: ' . $e->getMessage());
                $failure = $this->mostRetryable($failure, $e);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Get the crm record id of an associated model. Creates the record if it isn't in the CRM yet.
     *
     * @param Model $model
     * @param string $objectType
     * @param string $provider
     * @param string $environment
     * @return string|null
     * @throws SyncModelToCrmException
     */
    private function resolveAssociatedCrmId(Model $model, string $objectType, string $provider, string $environment): ?string
    {
        // already mapped, nothing to do
        $keyLookup = $this->findKeyLookup($model, $provider, $environment, $objectType);
        if (!empty($keyLookup?->ext_object_id)) {
            return (string) $keyLookup->ext_object_id;
        }

        $mapping = $model->syncModelCrmPropertyMapping[$provider] ?? [];
        if (empty($mapping)) {
            $this->logger->errorMid('Association skipped: `' . get_class($model) . '` has no `' . $provider . '` property mapping.');
            return null;
        }

        $crmObject = $this->connectProvider(
            $provider,
            $environment,
            $this->logger->getLogIdentifier() . '[' . $environment . '][' . $provider . '][assoc: ' . $objectType . ']'
        );

        try {
            $crmObject->setup($model, $mapping);

            return $this->whileLocked($model, $provider, $environment, function () use ($model, $crmObject, $provider, $environment, $objectType) {
                // another sync could have created it while we waited for the lock
                $keyLookup = $this->findKeyLookup($model, $provider, $environment, $objectType);
                if (!empty($keyLookup?->ext_object_id)) {
                    return (string) $keyLookup->ext_object_id;
                }

                $crmObject->load(null, $this->filterValues($model, $model->syncModelCrmUniqueSearch[$provider] ?? []));
                $crmObject->getCrmObjectItem() === null ? $crmObject->create() : $crmObject->update();
                $this->rememberCrmObject($model, $crmObject, $provider, $environment, $objectType, $keyLookup);

                return $this->crmObjectId($crmObject);
            });
        } finally {
            $crmObject->disconnect();
        }
    }

    // --------------------------------------------------------------
    // -- helpers ---------------------------------------------------
    // --------------------------------------------------------------

    /**
     * Find or create the crm record of an unmapped model, while no other sync can do the same.
     * Otherwise two syncs could both find nothing, and both create it.
     *
     * @param Model $model
     * @param string $provider
     * @param string $environment
     * @param Closure $callback
     * @return mixed The result of the callback
     * @throws SyncModelToCrmException
     */
    private function whileLocked(Model $model, string $provider, string $environment, Closure $callback): mixed
    {
        // Other syncs can't see our mapping before the transaction is committed, so a lock wouldn't help.
        // A failed query of a database lock could even break the transaction.
        $inTransaction = app()->bound('db.transactions') && app('db.transactions')->callbackApplicableTransactions()->isNotEmpty();
        if ($inTransaction || !Cache::getStore() instanceof LockProvider) {
            return $callback();
        }

        $lock = null;
        try {
            $lock = Cache::lock('sync-modeltocrm:' . implode(':', [$provider, $environment, $model->getTable(), $model->getKey()]), self::LOCK_SECONDS);
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw new CrmApiException('Another sync is still creating the ' . $provider . ' record of `' . $model->getTable() . '` id `' . $model->getKey() . '`.', retryable: true);
        } catch (Throwable $e) {
            // a cache problem shouldn't stop the sync
            $this->logger->errorHigh('Syncing without a lock, because the cache failed: ' . get_class($e));
            $lock = null;
        }

        try {
            return $callback();
        } finally {
            try {
                $lock?->release();
            } catch (Throwable $e) {
                $this->logger->errorHigh('The sync lock was not released, because the cache failed: ' . get_class($e));
            }
        }
    }

    /**
     * Pick the failure to throw. The queue only retries when that one is temporary, so it goes first.
     *
     * @param CrmApiException|null $current
     * @param CrmApiException $new
     * @return CrmApiException
     */
    private function mostRetryable(?CrmApiException $current, CrmApiException $new): CrmApiException
    {
        return $current === null || (!$current->isRetryable() && $new->isRetryable()) ? $new : $current;
    }

    /**
     * Create and connect the controller of a provider
     *
     * @param string $provider
     * @param string $environment
     * @param string $logIdentifier
     * @return CrmControllerInterface
     * @throws SyncModelToCrmException
     */
    private function connectProvider(string $provider, string $environment, string $logIdentifier): CrmControllerInterface
    {
        $controller = config('sync_modeltocrm.api.providers.' . $provider . '.controller');
        if (empty($controller)) {
            throw new ConfigurationException('No provider controller found for `' . $provider . '`.');
        }

        $crmObject = app($controller);
        if (!$crmObject instanceof CrmControllerInterface) {
            throw new ConfigurationException('The provider controller `' . $controller . '` must implement ' . CrmControllerInterface::class . '.');
        }

        return $crmObject->connect($environment, $logIdentifier);
    }

    /**
     * Get the crm object type of a model (contact, company, deal etc.)
     *
     * @param Model $model
     * @param string $provider
     * @return string
     * @throws ConfigurationException
     */
    private function resolveObjectType(Model $model, string $provider): string
    {
        return CrmObjectType::resolve($model, $provider) ?? throw new ConfigurationException(
            'No `' . $provider . '` object type found for `' . get_class($model) . '`. Set `$syncModelCrmRelatedObject` on the model, or add its table to `object_table_mapping`.'
        );
    }

    /**
     * Replace the local property names of the unique filters with their values. The provider doesn't know
     * the casts of the model, so a date without a time is converted here.
     *
     * @param Model $model
     * @param array $filters
     * @return array
     */
    private function filterValues(Model $model, array $filters): array
    {
        $values = [];
        foreach ($filters as $localProperty => $crmProperty) {
            $value = $model->{$localProperty} ?? null;
            $values[$crmProperty] = $value instanceof DateTimeInterface && DateAttribute::isDateOnly($model, (string) $localProperty)
                ? $value->format('Y-m-d')
                : $value;
        }
        return $values;
    }

    /**
     * Find the mapping between a model and its crm record
     *
     * @param Model $model
     * @param string $provider
     * @param string $environment
     * @param string $objectType
     * @return SmtcExternalKeyLookup|null
     */
    private function findKeyLookup(Model $model, string $provider, string $environment, string $objectType): ?SmtcExternalKeyLookup
    {
        return SmtcExternalKeyLookup::where('object_id', $model->getKey())
            ->where('object_type', $model->getTable())
            ->where('ext_provider', $provider)
            ->where('ext_environment', $environment)
            ->where('ext_object_type', $objectType)
            ->first();
    }

    /**
     * Save the mapping between a model and its crm record, if it's new or has changed
     *
     * @param Model $model
     * @param CrmControllerInterface $crmObject
     * @param string $provider
     * @param string $environment
     * @param string $objectType
     * @param SmtcExternalKeyLookup|null $keyLookup The current mapping
     * @return void
     */
    private function rememberCrmObject(
        Model $model,
        CrmControllerInterface $crmObject,
        string $provider,
        string $environment,
        string $objectType,
        ?SmtcExternalKeyLookup $keyLookup
    ): void {
        $crmObjectId = $this->crmObjectId($crmObject);
        if ($crmObjectId === null || (string) $keyLookup?->ext_object_id === $crmObjectId) {
            return;
        }

        SmtcExternalKeyLookup::updateKeyLookup(
            (string) $model->getKey(),
            $model->getTable(),
            $provider,
            $environment,
            $objectType,
            $crmObjectId
        );
        $crmObject->logger->infoLow('CRM Object Key Lookup saved. `' . $model->getKey() . '` to `' . $crmObjectId . '`');
    }

    /**
     * Get the id of the loaded crm record
     *
     * @param CrmControllerInterface $crmObject
     * @return string|null
     */
    private function crmObjectId(CrmControllerInterface $crmObject): ?string
    {
        $crmRecord = $crmObject->getCrmObjectItem();
        return empty($crmRecord['id']) ? null : (string) $crmRecord['id'];
    }

    /**
     * Check if an environment or provider should be processed
     *
     * @param string $current
     * @param array|string|null $requested Empty for all
     * @return bool
     */
    private function isRequested(string $current, array|string|null $requested = null): bool
    {
        return empty($requested) || in_array($current, (array) $requested, true);
    }
}
