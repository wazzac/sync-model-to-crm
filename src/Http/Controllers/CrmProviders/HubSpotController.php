<?php

namespace Wazza\SyncModelToCrm\Http\Controllers\CrmProviders;

use Wazza\SyncModelToCrm\Exceptions\ConfigurationException;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Helpers\CrmObjectType;
use Wazza\SyncModelToCrm\Http\Contracts\CrmControllerInterface;
use Wazza\SyncModelToCrm\Http\Contracts\SupportsRestore;
use Wazza\SyncModelToCrm\Http\Controllers\Logger\LogController;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

use HubSpot\Config;
use HubSpot\Factory;
use HubSpot\Client\Crm\Associations\V4\ApiException as AssociationsApiException;
use HubSpot\Client\Crm\Associations\V4\Model\AssociationSpec;
use HubSpot\Client\Crm\Associations\V4\Model\Error as AssociationsError;
use HubSpot\Client\Crm\Objects\ApiException as ObjectsApiException;
use HubSpot\Client\Crm\Objects\Model\Error as ObjectsError;
use HubSpot\Client\Crm\Objects\Model\Filter;
use HubSpot\Client\Crm\Objects\Model\FilterGroup;
use HubSpot\Client\Crm\Objects\Model\ModelInterface;
use HubSpot\Client\Crm\Objects\Model\PublicObjectSearchRequest;
use HubSpot\Client\Crm\Objects\Model\SimplePublicObjectInput;
use HubSpot\Client\Crm\Objects\Model\SimplePublicObjectInputForCreate;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Stringable;
use UnitEnum;

/**
 * HubSpot provider
 *
 * Uses named arguments for the HubSpot client on purpose: v14 of the client swapped the
 * first two arguments of `update()`, and we support v10 to v15.
 */
class HubSpotController implements CrmControllerInterface, SupportsRestore
{
    private const PROVIDER = 'hubspot';

    // Life Cycle Stages (Property Name `lifecyclestage`; for both contacts and companies)
    // -------------------------
    public const LIFECYCLE_STAGE_PROPERTY_NAME  = 'lifecyclestage';
    // Stages:
    public const LIFECYCLE_STAGE__SUBSCRIBER    = 'subscriber';
    public const LIFECYCLE_STAGE__LEAD          = 'lead';
    public const LIFECYCLE_STAGE__MQL           = 'marketingqualifiedlead';
    public const LIFECYCLE_STAGE__SQL           = 'salesqualifiedlead';
    public const LIFECYCLE_STAGE__OPPORTUNITY   = 'opportunity';
    public const LIFECYCLE_STAGE__CUSTOMER      = 'customer';
    public const LIFECYCLE_STAGE__EVANGELIST    = 'evangelist';
    public const LIFECYCLE_STAGE__OTHER         = 'other';

    // Contact Property - Lead Status (key: hs_lead_status)
    // -------------------------
    public const CRM_CONTACT_LEAD_STATUS__NEW                   = 'NEW';
    public const CRM_CONTACT_LEAD_STATUS__OPEN                  = 'OPEN';
    public const CRM_CONTACT_LEAD_STATUS__IN_PROGRESS           = 'IN_PROGRESS';
    public const CRM_CONTACT_LEAD_STATUS__OPEN_DEAL             = 'OPEN_DEAL';
    public const CRM_CONTACT_LEAD_STATUS__UNQUALIFIED           = 'UNQUALIFIED';
    public const CRM_CONTACT_LEAD_STATUS__ATTEMPTED_TO_CONTACT  = 'ATTEMPTED_TO_CONTACT';
    public const CRM_CONTACT_LEAD_STATUS__CONNECTED             = 'CONNECTED';
    public const CRM_CONTACT_LEAD_STATUS__BAD_TIMING            = 'BAD_TIMING';
    public const CRM_CONTACT_LEAD_STATUS__DELETED               = 'DELETED';

    // --- Associations types & categories
    // @link https://developers.hubspot.com/docs/api-reference/crm-associations-v4/guide
    public const ASSOCIATION_CATEGORY__HUBSPOT_DEFINED = 'HUBSPOT_DEFINED'; // this is the default category with type ids listed in the url above

    // Company to ...
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_COMPANY            = 450;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_CONTACT_PRIMARY    = 2;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_CONTACT            = 280;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_DEAL_PRIMARY       = 6;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_DEAL               = 342;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_TICKET_PRIMARY     = 25;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_TICKET             = 340;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_PARENT_COMPANY     = 14;
    public const ASSOCIATION_TYPE_ID__COMPANY_TO_CHILD_COMPANY      = 13;
    // Contact to ...
    public const ASSOCIATION_TYPE_ID__CONTACT_TO_COMPANY_PRIMARY    = 1;
    public const ASSOCIATION_TYPE_ID__CONTACT_TO_COMPANY            = 279;
    public const ASSOCIATION_TYPE_ID__CONTACT_TO_CONTACT            = 449;
    public const ASSOCIATION_TYPE_ID__CONTACT_TO_DEAL               = 4;
    public const ASSOCIATION_TYPE_ID__CONTACT_TO_TICKET             = 15;
    // Deal to ...
    public const ASSOCIATION_TYPE_ID__DEAL_TO_DEAL                  = 451;
    public const ASSOCIATION_TYPE_ID__DEAL_TO_CONTACT               = 3;
    public const ASSOCIATION_TYPE_ID__DEAL_TO_COMPANY_PRIMARY       = 5;
    public const ASSOCIATION_TYPE_ID__DEAL_TO_COMPANY               = 341;
    public const ASSOCIATION_TYPE_ID__DEAL_TO_TICKET                = 27;
    public const ASSOCIATION_TYPE_ID__DEAL_TO_LINE_ITEM             = 19;
    // Ticket to ...
    public const ASSOCIATION_TYPE_ID__TICKET_TO_TICKET              = 452;
    public const ASSOCIATION_TYPE_ID__TICKET_TO_CONTACT             = 16;
    public const ASSOCIATION_TYPE_ID__TICKET_TO_COMPANY_PRIMARY     = 26;
    public const ASSOCIATION_TYPE_ID__TICKET_TO_COMPANY             = 339;
    public const ASSOCIATION_TYPE_ID__TICKET_TO_DEAL                = 28;
    // Line item to ...
    public const ASSOCIATION_TYPE_ID__LINE_ITEM_TO_DEAL             = 20;

    /**
     * The CRM object types supported by default, with their names in the HubSpot API.
     * Custom objects are supported by their type id (e.g. `2-3465404`) or fully
     * qualified name (e.g. `p1234_car`).
     */
    private const OBJECT_TYPES = [
        'contact'   => 'contacts',
        'company'   => 'companies',
        'deal'      => 'deals',
        'ticket'    => 'tickets',
        'product'   => 'products',
        'line_item' => 'line_items',
    ];

    /**
     * The logger instance
     *
     * @var LogController
     */
    public $logger;

    /**
     * The HubSpot API client
     *
     * @var \HubSpot\Discovery\Discovery|null
     */
    public $client;

    /**
     * The HubSpot object properties that will drive the insert and update process
     * Example: ['firstname' => 'Jane', 'email' => 'jane@example.com']
     *
     * @var array<string, string|null>
     */
    private $properties = [];

    /**
     * The HubSpot object delete rules
     * Example: [
     *   'hard_delete' => false,
     *   'soft_delete' => [
     *       'lifecyclestage' => 'other',
     *       'hs_lead_status' => 'DELETED',
     *   ]
     * ]
     *
     * @var array
     */
    private $deleteRules = [];

    /**
     * The HubSpot object active rules
     * Example: ['lifecyclestage' => 'customer', 'hs_lead_status' => 'OPEN']
     *
     * @var array
     */
    private $activeRules = [];

    /**
     * Is the local model soft deleted?
     *
     * @var bool
     */
    private $modelTrashed = false;

    /**
     * The CRM provider environment to use
     * (e.g. production, sandbox, etc.)
     *
     * @var string
     */
    private $environment = null;

    /**
     * The HubSpot CRM object type, e.g. contact, company, deal or ticket
     *
     * @var string|null
     */
    private $crmObjectType;

    /**
     * The HubSpot CRM object (search result)
     *
     * @var ModelInterface|null
     */
    private $crmObject;

    /**
     * The HubSpot CRM object item (the actual record)
     *
     * @var ModelInterface|null
     */
    private $crmObjectItem;

    /**
     * Connect to the HubSpot API
     *
     * @param string|null $environment The environment to connect to (e.g. production, sandbox, etc.)
     * @param string|null $logIdentifier The log identifier to match event sessions (Important to match with the event that is calling it)
     * @return self
     * @throws ConfigurationException
     * @throws CrmApiException
     */
    public function connect(?string $environment = 'sandbox', ?string $logIdentifier = null): self
    {
        // set the logger instance and environment
        $this->logger = new LogController($logIdentifier);
        $this->environment = $environment;

        // load the crm environment configuration
        $envConf = config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.' . $this->environment);
        if (!is_array($envConf)) {
            throw new ConfigurationException('HubSpot environment configuration not found for `' . $this->environment . '`.');
        }

        // handled like a rejected token, so that a missing token doesn't stop models from being saved
        if (empty($envConf['access_token'])) {
            throw new CrmApiException('No HubSpot access token configured for the `' . $this->environment . '` environment.', 401);
        }

        // set the crm connection
        $config = new Config();
        $config->setAccessToken($envConf['access_token']);
        $host = $this->host($envConf['baseuri'] ?? null);
        if ($host !== null) {
            $config->setBasePath($host);
        }
        $this->client = Factory::create($this->httpClient(), $config);
        $this->logger->infoLow('CRM client (3rd party) created for the `' . $this->environment . '` environment.');
        return $this;
    }

    /**
     * Disconnect from the HubSpot API
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->client = null;
        $this->logger->infoLow('Client disconnected.');
    }

    /**
     * Check if the HubSpot API is connected
     *
     * @return bool
     */
    public function connected(): bool
    {
        return !is_null($this->client);
    }

    /**
     * Setup the property mappings for the HubSpot object
     *
     * @param Model $model
     * @param array $mapping
     * @return self
     * @throws SyncModelToCrmException
     */
    public function setup(Model $model, array $mapping): self
    {
        $this->requireConnection();

        // set the object type
        $this->crmObjectType = CrmObjectType::resolve($model, self::PROVIDER);
        $this->logger->infoLow('Object type set to: `' . $this->crmObjectType . '`.');

        // set the properties - only log their names, as the values can be personal data
        $this->properties = [];
        foreach ($mapping as $localProperty => $crmProperty) {
            $this->properties[$crmProperty] = $this->propertyValue($model->{$localProperty}, $model, $localProperty);
        }
        $this->logger->infoLow('Properties set: ' . implode(', ', array_keys($this->properties)));

        // set the model delete and active rules
        $this->deleteRules = [
            'hard_delete' => $model->syncModelCrmDeleteRules['hard_delete'][self::PROVIDER] ?? null,
            'soft_delete' => $model->syncModelCrmDeleteRules['soft_delete'][self::PROVIDER] ?? null,
        ];
        $this->activeRules = $model->syncModelCrmActiveRules[self::PROVIDER] ?? [];
        $this->modelTrashed = method_exists($model, 'trashed') && $model->trashed();
        $this->logger->infoLow('Delete rules set: ' . json_encode($this->deleteRules) . ', active rules set: ' . json_encode($this->activeRules));

        // all seems good
        return $this;
    }

    /**
     * Get the HubSpot CRM object (contains multiple crm records)
     * format: [
     *  'total' => 0,
     *  'results' => [],
     *  'paging' => []
     * ]
     *
     * @return ModelInterface|null
     */
    public function getCrmObject()
    {
        return $this->crmObject;
    }

    /**
     * Get the HubSpot CRM object item (the single crm record)
     *
     * @return ModelInterface|null
     */
    public function getCrmObjectItem()
    {
        return $this->crmObjectItem;
    }

    /**
     * Load data from the HubSpot API
     *
     * Only a record that really doesn't exist leaves the object item empty. Any other problem throws,
     * because treating it as "not found" would create a duplicate record.
     *
     * @param string|null $crmObjectPrimaryKey Best case, the key lookup object primary key (when already mapped)
     * @param array $searchFilters The filters to apply to find the specific crm object
     * @return self
     * @throws SyncModelToCrmException
     */
    public function load(?string $crmObjectPrimaryKey = null, array $searchFilters = []): self
    {
        $objectType = $this->apiObjectType();

        // flush the object
        $this->crmObjectFlush();
        $this->crmObjectItemFlush();

        // (1) load the record by its id
        if (!empty($crmObjectPrimaryKey)) {
            $this->logger->infoMid('Loading ' . $this->crmObjectType . ' by id: ' . $crmObjectPrimaryKey);
            try {
                $this->crmObjectItem = $this->request('load', fn () => $this->client->crm()->objects()->basicApi()->getById(
                    object_type: $objectType,
                    object_id: $crmObjectPrimaryKey,
                    properties: $this->propertyNames()
                ));
                return $this;
            } catch (CrmApiException $e) {
                if ($e->getStatusCode() !== 404) {
                    throw $e;
                }
                $this->logger->warningMid('CRM record ' . $crmObjectPrimaryKey . ' does not exist (any more). Searching for it instead.');
            }
        }

        // (2) search for it by the unique filters
        // An empty filter value must never reach HubSpot, as it could match an unrelated record
        $searchFilters = array_map(fn ($value) => $this->propertyValue($value), $searchFilters);
        if (empty($searchFilters) || in_array('', array_map('strval', $searchFilters), true)) {
            $this->logger->warningMid('No search done, because there are no unique search filters or one of their values is empty.');
            return $this;
        }

        $this->logger->infoMid('Searching for ' . $this->crmObjectType . ' by: ' . implode(', ', array_keys($searchFilters)));
        $filters = [];
        foreach ($searchFilters as $property => $value) {
            $filters[] = new Filter(['operator' => 'EQ', 'property_name' => $property, 'value' => $value]);
        }
        $searchRequest = new PublicObjectSearchRequest([
            'filter_groups' => [new FilterGroup(['filters' => $filters])],
            'properties' => $this->propertyNames(),
            'limit' => 1,
        ]);
        $this->crmObject = $this->request('search', fn () => $this->client->crm()->objects()->searchApi()->doSearch(
            object_type: $objectType,
            public_object_search_request: $searchRequest
        ));

        // also set the object item (use the first record as the filter should find a unique record)
        $this->crmObjectItem = $this->crmObject['results'][0] ?? null;

        // return the object
        return $this;
    }

    /**
     * Create a new record in the HubSpot API
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function create(): self
    {
        $this->logger->infoMid('Create new record...');
        $objectType = $this->apiObjectType();
        $this->requireProperties();

        // flush the object
        $this->crmObjectItemFlush();

        // set the final create properties - the active rules don't apply to a soft deleted model
        $properties = array_merge($this->properties, $this->modelTrashed ? [] : $this->normalizeRules($this->activeRules));
        $input = new SimplePublicObjectInputForCreate([
            'properties' => array_filter($properties, fn ($value) => $value !== null),
        ]);

        try {
            $this->crmObjectItem = $this->request('create', fn () => $this->client->crm()->objects()->basicApi()->create(
                object_type: $objectType,
                simple_public_object_input_for_create: $input
            ));
        } catch (CrmApiException $e) {
            // New records take a moment to show up in the search results. If HubSpot
            // tells us that the record exists, then use that one.
            $existingId = $this->existingIdFromConflict($e);
            if ($existingId === null) {
                throw $e;
            }
            $this->logger->infoMid('The record already exists. Updating ' . $existingId . ' instead.');
            $this->load($existingId);
            return $this->crmObjectItemLoaded() ? $this->update() : throw $e;
        }

        $this->logger->infoLow('Record created. Id: ' . $this->crmObjectItem['id']);

        // all seems good
        return $this;
    }

    /**
     * Update a record in the HubSpot API. Only sends the properties that are different in HubSpot.
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function update(): self
    {
        $this->logger->infoMid('Updating record...');
        $this->requireProperties();
        return $this->patch($this->properties);
    }

    /**
     * Update a record in the HubSpot API and apply the active rules
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function restore(): self
    {
        $this->logger->infoMid('Restoring record...');
        $this->requireProperties();
        return $this->patch(array_merge($this->properties, $this->normalizeRules($this->activeRules)));
    }

    /**
     * Delete a record in the HubSpot API
     * Use the delete rules to determine the action to take. A rule that is `false` or not set disables it.
     *
     * @param bool $soft true: apply the `soft_delete` properties, false: archive the record
     * @return self
     * @throws SyncModelToCrmException
     */
    public function delete(bool $soft = true): self
    {
        $this->logger->infoMid('Deleting record...');
        $objectType = $this->apiObjectType();
        $this->requireItem();

        $rule = $this->deleteRules[$soft ? 'soft_delete' : 'hard_delete'] ?? null;
        if (empty($rule)) {
            $this->logger->infoMid('The ' . ($soft ? 'soft' : 'hard') . ' delete rule is disabled or not set. Skipping.');
            return $this;
        }

        if ($soft) {
            if (!is_array($rule)) {
                throw new ConfigurationException('The HubSpot `soft_delete` rule must be `false` or an array of properties.');
            }
            return $this->patch($this->normalizeRules($rule));
        }

        $this->request('archive', fn () => $this->client->crm()->objects()->basicApi()->archive(
            object_type: $objectType,
            object_id: (string) $this->crmObjectItem['id']
        ));
        $this->crmObjectItemFlush();
        $this->logger->infoLow('Record archived.');

        // all seems good
        return $this;
    }

    /**
     * Load, compare and sync the model associations to the CRM
     *
     * IMPORTANT: the local model is leading. The record's associations with other `$toObjectType`
     * objects are removed, except those in `$keepObjectIds`.
     *
     * @param string $toObjectType The object type to associate to, e.g. contact, company, deal or ticket
     * @param string $toObjectId The object id to associate to (PK)
     * @param array $associationSpec The array containing association specification. Example: [['association_type_id' => 1, 'association_category' => 'HUBSPOT_DEFINED'], [... ]]
     * @param array|null $keepObjectIds Other object ids that should stay associated. `null` to remove nothing.
     * @return self
     * @throws SyncModelToCrmException
     */
    public function associate(string $toObjectType, string $toObjectId, array $associationSpec = [], ?array $keepObjectIds = []): self
    {
        $this->logger->infoMid('Process Associations...', [], $toObjectType);
        $fromType = $this->apiObjectType();
        $toType = $this->apiObjectType($toObjectType);
        $this->requireItem();

        // make sure we have an object id
        if (empty($toObjectId)) {
            throw new SyncModelToCrmException('HubSpot object id not set.');
        }

        // make sure we have association rules set, if not; simply return the object and log a note
        if (empty($associationSpec)) {
            $this->logger->infoMid('No association rules set. Skipping association process.', [], $toObjectType);
            return $this;
        }

        $fromId = (string) $this->crmObjectItem['id'];
        $api = $this->client->crm()->associations()->v4()->basicApi();

        // ------------------------------
        // (1) compare the current associations with what we need
        $associated = false;
        $obsoleteIds = [];
        $after = null;
        do {
            $page = $this->request('load associations', fn () => $api->getPage(
                object_type: $fromType,
                object_id: $fromId,
                to_object_type: $toType,
                after: $after,
                limit: 500
            ));
            foreach ($page['results'] ?? [] as $current) {
                $currentId = (string) $current['to_object_id'];
                if ($currentId === $toObjectId) {
                    $associated = $this->hasAssociationSpecs($associationSpec, $current['association_types'] ?? []);
                } elseif ($keepObjectIds !== null && !in_array($currentId, array_map('strval', $keepObjectIds), true)) {
                    $obsoleteIds[] = $currentId;
                }
            }
            $after = $page['paging']['next']['after'] ?? null;
        } while (!empty($after));

        // ------------------------------
        // (2) create the association, or replace its labels. Done before removing the
        // others, so that a failure can't leave the record without any association
        if (!$associated) {
            $specs = array_map(fn (array $spec) => new AssociationSpec([
                'association_category' => $spec['association_category'],
                'association_type_id' => $spec['association_type_id'],
            ]), array_values($associationSpec));
            $this->request('associate', fn () => $api->create(
                object_type: $fromType,
                object_id: $fromId,
                to_object_type: $toType,
                to_object_id: $toObjectId,
                association_spec: $specs
            ));
            $this->logger->infoLow('Association created. Object ID: ' . $toObjectId . '; Association Spec: ' . json_encode($associationSpec), [], $toObjectType);
        }

        // ------------------------------
        // (3) remove the associations that don't exist locally
        foreach ($obsoleteIds as $obsoleteId) {
            $this->request('remove association', fn () => $api->archive(
                object_type: $fromType,
                object_id: $fromId,
                to_object_type: $toType,
                to_object_id: $obsoleteId
            ));
            $this->logger->infoLow('Association deleted. Object ID: ' . $obsoleteId, [], $toObjectType);
        }

        // all done
        $this->logger->infoMid('Associations processed.', [], $toObjectType);
        return $this;
    }

    // --------------------------------------------------------------
    // --- helpers
    // --------------------------------------------------------------

    /**
     * Check if the HubSpot CRM object is loaded (has multiple data set)
     *
     * @return bool
     */
    public function crmObjectLoaded(): bool
    {
        return !is_null($this->crmObject);
    }

    /**
     * Check if the HubSpot CRM object item is loaded (has single data set)
     *
     * @return bool
     */
    public function crmObjectItemLoaded(): bool
    {
        return !is_null($this->crmObjectItem);
    }

    /**
     * Flush the HubSpot CRM object
     *
     * @return void
     */
    public function crmObjectFlush(): void
    {
        $this->crmObject = null;
    }

    /**
     * Flush the HubSpot CRM object item
     *
     * @return void
     */
    public function crmObjectItemFlush(): void
    {
        $this->crmObjectItem = null;
    }

    /**
     * Get the HubSpot CRM object record total
     *
     * @return int
     */
    public function getCrmObjectTotal(): int
    {
        if (!$this->crmObjectLoaded()) {
            return 0;
        }
        return $this->crmObject['total'] ?? 0;
    }

    /**
     * Get the HubSpot CRM object results
     *
     * @return array
     */
    public function getCrmObjectResults(): array
    {
        if (!$this->crmObjectLoaded()) {
            return [];
        }
        return $this->crmObject['results'] ?? [];
    }

    /**
     * Get the HubSpot CRM object first result
     *
     * @return ModelInterface|null
     */
    public function getCrmObjectFirstItem()
    {
        if (!$this->crmObjectLoaded()) {
            return null;
        }
        return $this->crmObject['results'][0] ?? null;
    }

    /**
     * Get the HubSpot CRM object paging
     *
     * @return ModelInterface|null
     */
    public function getCrmObjectPaging()
    {
        if (!$this->crmObjectLoaded()) {
            return null;
        }
        return $this->crmObject['paging'] ?? null;
    }

    // --------------------------------------------------------------
    // --- http (not part of interface) -----------------------------
    // --------------------------------------------------------------

    /**
     * Create the http client. Override this to add your own middleware.
     *
     * @return ClientInterface
     */
    protected function httpClient(): ClientInterface
    {
        $handler = $this->httpHandler();
        $handler->push(Middleware::retry(
            fn (int $retries, RequestInterface $request, ?ResponseInterface $response = null) =>
                $response !== null && $this->shouldRetry($retries, $request, $response),
            fn (int $retries, ?ResponseInterface $response = null) => $this->retryDelay($retries, $response)
        ), 'smtc_retry');

        return new Client([
            'handler' => $handler,
            'timeout' => (float) config('sync_modeltocrm.http.timeout', 30),
            'connect_timeout' => (float) config('sync_modeltocrm.http.connect_timeout', 10),
        ]);
    }

    /**
     * Create the http handler
     *
     * @return HandlerStack
     */
    protected function httpHandler(): HandlerStack
    {
        return HandlerStack::create();
    }

    /**
     * Should a response be retried? A rate limited request was never processed, so it's always safe.
     * After a server error we can't know that, so then anything that creates a record isn't retried.
     *
     * @param int $retries
     * @param RequestInterface $request
     * @param ResponseInterface $response
     * @return bool
     */
    private function shouldRetry(int $retries, RequestInterface $request, ResponseInterface $response): bool
    {
        if ($retries >= (int) config('sync_modeltocrm.http.max_retries', 2)) {
            return false;
        }
        if ($response->getStatusCode() === 429) {
            return true;
        }
        $repeatable = $request->getMethod() !== 'POST' || str_ends_with($request->getUri()->getPath(), '/search');
        return $repeatable && in_array($response->getStatusCode(), [500, 502, 503, 504], true);
    }

    /**
     * Get the delay before a retry, in milliseconds. Follows the `Retry-After` header up to 10 seconds.
     *
     * @param int $retries
     * @param ResponseInterface|null $response
     * @return int
     */
    protected function retryDelay(int $retries, ?ResponseInterface $response = null): int
    {
        $retryAfter = $response?->getHeaderLine('Retry-After');
        $seconds = is_numeric($retryAfter) ? (float) $retryAfter : 2 ** ($retries - 1);
        return (int) (1000 * max(0, min(10, $seconds)));
    }

    /**
     * Run a HubSpot request and convert its errors
     *
     * @template T
     * @param string $action Used in the error message
     * @param callable(): T $callback
     * @return T
     * @throws CrmApiException
     */
    private function request(string $action, callable $callback): mixed
    {
        $this->requireConnection();

        try {
            $response = $callback();
        } catch (ObjectsApiException | AssociationsApiException $e) {
            $body = $e->getResponseBody();
            $body = $body === null || is_string($body) ? $body : json_encode($body);
            throw $this->apiException($action, (int) $e->getCode(), $body, $e);
        }

        // some errors are returned instead of thrown
        if ($response instanceof ObjectsError || $response instanceof AssociationsError) {
            throw $this->apiException($action, 0, (string) $response);
        }

        return $response;
    }

    /**
     * Create an exception without any personal data in its message
     *
     * @param string $action
     * @param int $status
     * @param string|null $body
     * @param Exception|null $previous
     * @return CrmApiException
     */
    private function apiException(string $action, int $status, ?string $body, ?Exception $previous = null): CrmApiException
    {
        $error = json_decode((string) $body, true);
        $error = is_array($error) ? $error : [];

        $message = 'HubSpot could not ' . $action . ' the ' . $this->crmObjectType . '. Status: ' . ($status ?: 'no response');
        foreach (['category', 'correlationId'] as $detail) {
            if (is_string($error[$detail] ?? null)) {
                $message .= ', ' . $detail . ': ' . $error[$detail];
            }
        }
        $this->logger->errorLow('HubSpot response: ' . ($error['message'] ?? 'none'));

        return new CrmApiException($message . '.', $status, $body, $previous);
    }

    /**
     * Get the id from a "Contact already exists. Existing ID: 123" response
     *
     * @param CrmApiException $exception
     * @return string|null
     */
    private function existingIdFromConflict(CrmApiException $exception): ?string
    {
        if (
            $exception->getStatusCode() === 409 &&
            preg_match('/Existing ID:\s*(\d+)/i', (string) $exception->getResponseBody(), $matches)
        ) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Get the scheme and host of the configured uri. The HubSpot client adds the paths itself.
     *
     * @param string|null $uri
     * @return string|null
     */
    private function host(?string $uri): ?string
    {
        $parts = parse_url((string) $uri);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    // --------------------------------------------------------------
    // --- private helpers (not part of interface) ------------------
    // --------------------------------------------------------------

    /**
     * Send the properties that differ from the loaded record
     *
     * @param array<string, string|null> $properties
     * @return self
     * @throws SyncModelToCrmException
     */
    private function patch(array $properties): self
    {
        $objectType = $this->apiObjectType();
        $this->requireItem();

        // `null`, an empty string and a missing property all mean "no value" in HubSpot
        $current = (array) ($this->crmObjectItem['properties'] ?? []);
        $changed = array_filter(
            $properties,
            fn ($value, $property) => (string) $value !== (string) ($current[$property] ?? ''),
            ARRAY_FILTER_USE_BOTH
        );
        if (empty($changed)) {
            $this->logger->infoMid('The CRM record is already up to date.');
            return $this;
        }

        if (config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.clear_null_values', false)) {
            $changed = array_map('strval', $changed);
        }

        $this->crmObjectItem = $this->request('update', fn () => $this->client->crm()->objects()->basicApi()->update(
            object_type: $objectType,
            object_id: (string) $this->crmObjectItem['id'],
            simple_public_object_input: new SimplePublicObjectInput(['properties' => $changed])
        ));
        $this->logger->infoLow('Record updated. Properties: ' . implode(', ', array_keys($changed)));

        return $this;
    }

    /**
     * Convert a local value to the string that HubSpot expects
     *
     * @param mixed $value
     * @param Model|null $model
     * @param string|null $attribute
     * @return string|null
     */
    private function propertyValue(mixed $value, ?Model $model = null, ?string $attribute = null): ?string
    {
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            // a date has no time or timezone, a datetime is always UTC
            $value instanceof DateTimeInterface => $model !== null && $this->isDateAttribute($model, $attribute)
                ? $value->format('Y-m-d')
                : DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            // multiple checkboxes are separated by a semicolon
            is_array($value) => array_is_list($value) && count($value) === count(array_filter($value, 'is_scalar'))
                ? implode(';', $value)
                : json_encode($value),
            is_object($value) && !$value instanceof Stringable => json_encode($value),
            default => (string) $value,
        };
    }

    /**
     * Is the attribute cast to a date without a time?
     *
     * @param Model $model
     * @param string|null $attribute
     * @return bool
     */
    private function isDateAttribute(Model $model, ?string $attribute): bool
    {
        $cast = $model->getCasts()[$attribute] ?? null;
        return is_string($cast) && in_array(explode(':', $cast)[0], ['date', 'immutable_date'], true);
    }

    /**
     * Convert the values of the active or delete rules
     *
     * @param mixed $rules
     * @return array<string, string|null>
     */
    private function normalizeRules(mixed $rules): array
    {
        return array_map(fn ($value) => $this->propertyValue($value), is_array($rules) ? $rules : []);
    }

    /**
     * Get the names of all the properties we need to compare
     *
     * @return array<int, string>
     */
    private function propertyNames(): array
    {
        $softDelete = $this->deleteRules['soft_delete'] ?? null;
        return array_values(array_unique(array_merge(
            array_keys($this->properties),
            array_keys($this->activeRules ?: []),
            array_keys(is_array($softDelete) ? $softDelete : [])
        )));
    }

    /**
     * Get the name of an object type in the HubSpot API
     *
     * @param string|null $objectType Defaults to the type of the model
     * @return string
     * @throws SyncModelToCrmException
     */
    private function apiObjectType(?string $objectType = null): string
    {
        $objectType ??= $this->crmObjectType;
        if (empty($objectType)) {
            throw new SyncModelToCrmException('HubSpot object type not set. First set the object type using the `setup` method.');
        }
        if (isset(self::OBJECT_TYPES[$objectType])) {
            return self::OBJECT_TYPES[$objectType];
        }
        if (preg_match('/^(\d+-\d+|p\d*_\w+)$/', $objectType)) {
            return $objectType;
        }
        throw new ConfigurationException('HubSpot object type (' . $objectType . ') not supported.');
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireConnection(): void
    {
        if (!$this->connected()) {
            throw new SyncModelToCrmException('HubSpot API not connected. Connect first using the `connect` method.');
        }
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireProperties(): void
    {
        if (empty($this->properties)) {
            throw new SyncModelToCrmException('HubSpot object properties not set. First set the properties using the `setup` method.');
        }
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireItem(): void
    {
        if (!$this->crmObjectItemLoaded()) {
            throw new SyncModelToCrmException('HubSpot object not loaded. First load the object using the `load` method.');
        }
    }

    /**
     * Check if all the required association specs exist. HubSpot adds its own unlabeled
     * and primary types to an association, so extra remote specs are fine.
     * Example:
     *  $required = [
     *      ['association_category' => "HUBSPOT_DEFINED", 'association_type_id' => 279],
     *  ];
     *
     *  $current = [
     *      ['category' => "HUBSPOT_DEFINED", 'type_id' => 1, 'label' => "Primary"],
     *      ['category' => "HUBSPOT_DEFINED", 'type_id' => 279, 'label' => null],
     *  ];
     *
     * @param array $required
     * @param iterable $current
     * @return bool
     */
    private function hasAssociationSpecs(array $required, iterable $current): bool
    {
        $existing = [];
        foreach ($current as $spec) {
            $existing[$spec['category'] . ':' . $spec['type_id']] = true;
        }
        foreach ($required as $spec) {
            if (!isset($existing[$spec['association_category'] . ':' . $spec['association_type_id']])) {
                return false;
            }
        }
        return true;
    }
}
