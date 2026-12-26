<?php

namespace Wazza\SyncModelToCrm\Http\Controllers\CrmProviders;

use Wazza\SyncModelToCrm\Exceptions\ConfigurationException;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Helpers\CrmObjectType;
use Wazza\SyncModelToCrm\Http\Contracts\CrmControllerInterface;
use Wazza\SyncModelToCrm\Http\Contracts\SupportsRestore;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\Concerns\InteractsWithCrm;
use Wazza\SyncModelToCrm\Http\Controllers\Logger\LogController;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Stringable;
use UnitEnum;

/**
 * Salesforce provider, for the REST API
 *
 * @link https://developer.salesforce.com/docs/atlas.en-us.api_rest.meta/api_rest/intro_rest.htm
 */
class SalesforceController implements CrmControllerInterface, SupportsRestore
{
    use InteractsWithCrm;

    private const PROVIDER = 'salesforce';

    /**
     * The supported object types (in lower case) with their Salesforce object. Some have the name that
     * other CRM's use, so that a model can share its object type. Custom objects (`Car__c`) work as well.
     */
    private const OBJECT_TYPES = [
        'contact'     => 'Contact',
        'person'      => 'Contact',
        'account'     => 'Account',
        'company'     => 'Account',
        'lead'        => 'Lead',
        'opportunity' => 'Opportunity',
        'deal'        => 'Opportunity',
        'case'        => 'Case',
        'ticket'      => 'Case',
        'product'     => 'Product2',
        'product2'    => 'Product2',
    ];

    /**
     * A record refers to another one with a lookup field: [from => [to => field]]
     * Opportunity to Contact is missing on purpose: its `ContactId` can't be updated.
     */
    private const ASSOCIATION_FIELDS = [
        'Contact'     => ['Account' => 'AccountId'],
        'Opportunity' => ['Account' => 'AccountId'],
        'Case'        => ['Account' => 'AccountId', 'Contact' => 'ContactId'],
    ];

    // Errors that can go away by themselves, although their http status suggests otherwise
    private const TEMPORARY_ERRORS = ['UNABLE_TO_LOCK_ROW', 'REQUEST_LIMIT_EXCEEDED', 'SERVER_UNAVAILABLE'];

    /**
     * The http client
     *
     * @var ClientInterface|null
     */
    public $client;

    /**
     * The configuration of the environment
     *
     * @var array
     */
    private $envConf = [];

    /**
     * The scheme and host of the configured uri
     *
     * @var string
     */
    private $loginHost = '';

    /**
     * The field types of the object, e.g. ['email' => 'email', 'annualrevenue' => 'currency']
     *
     * @var array<string, string>|null
     */
    private $fieldTypes = null;

    /**
     * The properties to sync, by their Salesforce field name
     *
     * @var array<string, mixed>
     */
    private $properties = [];

    /**
     * @var array
     */
    private $deleteRules = [];

    /**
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
     * The object type, e.g. contact, account, lead, opportunity or Car__c
     *
     * @var string|null
     */
    private $crmObjectType;

    /**
     * Connect to the Salesforce API. The access token is only requested with the first request.
     *
     * @param string|null $environment The environment to connect to (e.g. production, sandbox, etc.)
     * @param string|null $logIdentifier The log identifier to match event sessions
     * @return self
     * @throws ConfigurationException
     * @throws CrmApiException
     */
    public function connect(?string $environment = 'sandbox', ?string $logIdentifier = null): self
    {
        $this->logger = new LogController($logIdentifier);

        // load the crm environment configuration
        $envConf = config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.' . $environment);
        if (!is_array($envConf)) {
            throw new ConfigurationException('Salesforce environment configuration not found for `' . $environment . '`.');
        }

        // handled like rejected credentials, so that missing ones don't stop models from being saved
        $host = $this->host($envConf['baseuri'] ?? null);
        $hasClient = !empty($envConf['client_id']) && !empty($envConf['client_secret']);
        if ($host === null || (!$hasClient && empty($envConf['access_token']))) {
            throw new CrmApiException('No Salesforce url and credentials configured for the `' . $environment . '` environment.', 401);
        }

        $this->envConf = $envConf;
        $this->loginHost = $host;
        $this->client = $this->httpClient(['http_errors' => false, 'allow_redirects' => false]);
        $this->logger->infoLow('CRM client created for the `' . $environment . '` environment.');
        return $this;
    }

    /**
     * Disconnect from the Salesforce API
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->client = null;
        $this->logger->infoLow('Client disconnected.');
    }

    /**
     * Check if the Salesforce API is connected
     *
     * @return bool
     */
    public function connected(): bool
    {
        return !is_null($this->client);
    }

    /**
     * Setup the property mappings for the Salesforce object
     *
     * @param Model $model
     * @param array $mapping
     * @return self
     * @throws SyncModelToCrmException
     */
    public function setup(Model $model, array $mapping): self
    {
        $this->crmObjectType = CrmObjectType::resolve($model, self::PROVIDER);
        $this->fieldTypes = null;

        // set the properties - only log their names, as the values can be personal data
        $this->properties = [];
        foreach ($mapping as $localProperty => $crmProperty) {
            $this->properties[$crmProperty] = $this->propertyValue($crmProperty, $model->{$localProperty});
        }
        $this->logger->infoLow('Object type: `' . $this->crmObjectType . '`. Properties set: ' . implode(', ', array_keys($this->properties)));

        // set the model delete and active rules
        $this->deleteRules = [
            'hard_delete' => $model->syncModelCrmDeleteRules['hard_delete'][self::PROVIDER] ?? null,
            'soft_delete' => $model->syncModelCrmDeleteRules['soft_delete'][self::PROVIDER] ?? null,
        ];
        $this->activeRules = $this->normalizeRules($model->syncModelCrmActiveRules[self::PROVIDER] ?? []);
        $this->modelTrashed = method_exists($model, 'trashed') && $model->trashed();

        return $this;
    }

    /**
     * Load data from the Salesforce API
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
        $object = $this->apiObject();

        // flush the object
        $this->crmObjectFlush();
        $this->crmObjectItemFlush();

        // (1) load the record by its id
        if (!empty($crmObjectPrimaryKey)) {
            $this->logger->infoMid('Loading ' . $this->crmObjectType . ' by id: ' . $crmObjectPrimaryKey);
            try {
                $this->crmObjectItem = $this->record($this->request('load', 'GET', 'sobjects/' . $object . '/' . rawurlencode($crmObjectPrimaryKey), [
                    'query' => ['fields' => implode(',', $this->fieldNames())],
                ]));
                return $this;
            } catch (CrmApiException $e) {
                // a wrong url is a 404 too, but without one of these codes
                if ($e->getStatusCode() !== 404 || !array_intersect($this->errorCodes($e->getResponseBody()), ['NOT_FOUND', 'ENTITY_IS_DELETED'])) {
                    throw $e;
                }
                $this->logger->warningMid('CRM record ' . $crmObjectPrimaryKey . ' does not exist (any more). Searching for it instead.');
            }
        }

        // (2) search for it by the unique filters
        // An empty filter value must never be searched for, as it could match an unrelated record
        $conditions = [];
        foreach ($searchFilters as $property => $value) {
            $value = $this->propertyValue($property, $value);
            if ($this->isEmpty($value)) {
                $conditions = [];
                break;
            }
            $conditions[] = $property . ' = ' . $this->soqlLiteral($property, $value);
        }
        if (empty($conditions)) {
            $this->logger->warningMid('No search done, because there are no unique search filters or one of their values is empty.');
            return $this;
        }

        $this->logger->infoMid('Searching for ' . $this->crmObjectType . ' by: ' . implode(', ', array_keys($searchFilters)));
        $response = $this->request('search', 'GET', 'query', ['query' => [
            'q' => 'SELECT ' . implode(', ', $this->fieldNames()) . ' FROM ' . $object
                . ' WHERE ' . implode(' AND ', $conditions) . ' ORDER BY CreatedDate ASC LIMIT 1',
        ]]);
        if (!is_array($response['records'] ?? null)) {
            throw new CrmApiException('Salesforce returned an unexpected search result for the ' . $this->crmObjectType . '.');
        }

        $records = array_map(fn (array $record) => $this->record($record), $response['records']);
        $this->crmObject = ['total' => count($records), 'results' => $records, 'paging' => null];
        $this->crmObjectItem = $records[0] ?? null;
        return $this;
    }

    /**
     * Create a new record in the Salesforce API
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function create(): self
    {
        $this->logger->infoMid('Create new record...');
        $object = $this->apiObject();
        $this->requireProperties();
        $this->crmObjectItemFlush();

        // the active rules don't apply to a soft deleted model
        $properties = array_merge($this->properties, $this->modelTrashed ? [] : $this->activeRules);
        $properties = array_filter($properties, fn ($value) => !$this->isEmpty($value));

        $response = $this->request('create', 'POST', 'sobjects/' . $object, ['json' => (object) $properties]);
        if (empty($response['id'])) {
            throw new CrmApiException('Salesforce returned no id for the new ' . $this->crmObjectType . '.');
        }

        // the response only has the id
        $this->crmObjectItem = $this->record(['Id' => $response['id']] + $properties);
        $this->logger->infoLow('Record created. Id: ' . $response['id']);
        return $this;
    }

    /**
     * Update a record in the Salesforce API. Only sends the properties that are different in Salesforce.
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
     * Update a record in the Salesforce API and apply the active rules
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function restore(): self
    {
        $this->logger->infoMid('Restoring record...');
        $this->requireProperties();
        return $this->patch(array_merge($this->properties, $this->activeRules));
    }

    /**
     * Delete a record in the Salesforce API
     * Use the delete rules to determine the action to take. A rule that is `false` or not set disables it.
     *
     * @param bool $soft true: apply the `soft_delete` properties, false: move the record to the Recycle Bin
     * @return self
     * @throws SyncModelToCrmException
     */
    public function delete(bool $soft = true): self
    {
        $this->logger->infoMid('Deleting record...');
        $object = $this->apiObject();
        $this->requireItem();

        $rule = $this->deleteRules[$soft ? 'soft_delete' : 'hard_delete'] ?? null;
        if (empty($rule)) {
            $this->logger->infoMid('The ' . ($soft ? 'soft' : 'hard') . ' delete rule is disabled or not set. Skipping.');
            return $this;
        }

        if ($soft) {
            if (!is_array($rule)) {
                throw new ConfigurationException('The Salesforce `soft_delete` rule must be `false` or an array of properties.');
            }
            return $this->patch($this->normalizeRules($rule));
        }

        $this->request('delete', 'DELETE', 'sobjects/' . $object . '/' . $this->crmObjectItem['id']);
        $this->crmObjectItemFlush();
        $this->logger->infoLow('Record deleted.');
        return $this;
    }

    /**
     * Associate the loaded record with another one, by setting the lookup field that refers to it.
     * Such a field holds a single record, so it replaces the current association.
     *
     * @param string $toObjectType The object type to associate to, e.g. account or contact
     * @param string $toObjectId The object id to associate to (PK)
     * @param array $associationSpec Optional field names, e.g. [['field' => 'Reseller__c']]
     * @return self
     * @throws SyncModelToCrmException
     */
    public function associate(string $toObjectType, string $toObjectId, array $associationSpec = []): self
    {
        $this->logger->infoMid('Process Associations...', [], $toObjectType);
        $this->requireItem();

        $fields = isset($associationSpec['field'])
            ? [$associationSpec['field']]
            : array_filter(array_column($associationSpec, 'field'));
        if (empty($fields)) {
            $default = self::ASSOCIATION_FIELDS[$this->apiObject()][$this->apiObject($toObjectType)] ?? null;
            if ($default === null) {
                throw new ConfigurationException(
                    'No default Salesforce lookup field from ' . $this->crmObjectType . ' to ' . $toObjectType . '. Set the `field` in the association rule, or define it on the other model.'
                );
            }
            $fields = [$default];
        }

        // the current value isn't always loaded, and a needless update could start automations in Salesforce
        $current = array_change_key_case($this->crmObjectItem);
        $missing = array_filter($fields, fn (string $field) => !array_key_exists(strtolower($field), $current));
        if (!empty($missing)) {
            $this->crmObjectItem += $this->request('load', 'GET', 'sobjects/' . $this->apiObject() . '/' . $this->crmObjectItem['id'], [
                'query' => ['fields' => implode(',', $missing)],
            ]);
        }

        return $this->patch(array_fill_keys($fields, $toObjectId));
    }

    // --------------------------------------------------------------
    // --- private helpers (not part of interface) ------------------
    // --------------------------------------------------------------

    /**
     * Send the properties that differ from the loaded record
     *
     * @param array<string, mixed> $properties
     * @return self
     * @throws SyncModelToCrmException
     */
    private function patch(array $properties): self
    {
        $object = $this->apiObject();
        $this->requireItem();

        $clear = (bool) config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.clear_null_values', false);
        // field names aren't case sensitive in Salesforce
        $current = array_change_key_case($this->crmObjectItem);
        $changed = [];
        foreach ($properties as $property => $value) {
            if ($this->isEmpty($value)) {
                if (!$clear) {
                    continue;
                }
                $value = null;
            }
            if (!$this->isSame($property, $value, $current[strtolower($property)] ?? null)) {
                $changed[$property] = $value;
            }
        }
        if (empty($changed)) {
            $this->logger->infoMid('The CRM record is already up to date.');
            return $this;
        }

        $this->request('update', 'PATCH', 'sobjects/' . $object . '/' . $this->crmObjectItem['id'], ['json' => $changed]);
        $this->crmObjectItem = array_merge($this->crmObjectItem, $changed);
        $this->logger->infoLow('Record updated. Properties: ' . implode(', ', array_keys($changed)));
        return $this;
    }

    /**
     * Is a local value the same as the one in Salesforce?
     *
     * @param string $property
     * @param mixed $local
     * @param mixed $remote
     * @return bool
     */
    private function isSame(string $property, mixed $local, mixed $remote): bool
    {
        if ($this->isEmpty($local) || $this->isEmpty($remote)) {
            return $this->isEmpty($local) && $this->isEmpty($remote);
        }
        switch ($this->fieldType($property)) {
            case 'boolean':
                return $local === $remote;
            case 'int':
            case 'double':
            case 'currency':
            case 'percent':
                return is_numeric($local) && is_numeric($remote) && (float) $local === (float) $remote;
            case 'datetime':
                // Salesforce returns +0000 instead of Z
                return strtotime((string) $local) === strtotime((string) $remote);
            case 'multipicklist':
                // Salesforce returns the values in its own order
                $local = explode(';', (string) $local);
                $remote = explode(';', (string) $remote);
                sort($local);
                sort($remote);
                return $local === $remote;
            default:
                // Salesforce trims text
                return trim((string) $local) === trim((string) $remote);
        }
    }

    /**
     * Convert a local value to the type of the Salesforce field
     *
     * @param string $property
     * @param mixed $value
     * @return mixed
     * @throws SyncModelToCrmException
     */
    private function propertyValue(string $property, mixed $value): mixed
    {
        $type = $this->fieldType($property);
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        } elseif ($value instanceof UnitEnum) {
            $value = $value->name;
        }
        if ($this->isEmpty($value)) {
            return null;
        }

        if (in_array($type, ['date', 'datetime'], true)) {
            return $this->dateValue($type, $value);
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }
        if (is_array($value)) {
            return array_is_list($value) && count($value) === count(array_filter($value, 'is_scalar'))
                ? implode(';', $value)
                : json_encode($value);
        }
        if (is_object($value)) {
            $value = $value instanceof Stringable ? (string) $value : json_encode($value);
        }

        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => is_numeric($value) ? (int) round((float) $value) : $value,
            'double', 'currency', 'percent' => is_numeric($value) ? (float) $value : $value,
            default => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        };
    }

    /**
     * Convert a date to the format of Salesforce: a date has no time or timezone, a datetime is always UTC
     *
     * @param string $type date or datetime
     * @param mixed $value
     * @return mixed
     */
    private function dateValue(string $type, mixed $value): mixed
    {
        if (!$value instanceof DateTimeInterface) {
            try {
                $value = new DateTimeImmutable((string) $value);
            } catch (Exception) {
                // let Salesforce reject it
                return $value;
            }
        }
        return $type === 'date'
            ? $value->format('Y-m-d')
            : DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Write a value in a SOQL query. Text must be quoted, and all other types must not.
     *
     * @param string $property
     * @param mixed $value
     * @return string
     * @throws ConfigurationException
     */
    private function soqlLiteral(string $property, mixed $value): string
    {
        $type = $this->fieldType($property);
        $literal = match ($type) {
            'boolean' => $value ? 'true' : 'false',
            'int', 'double', 'currency', 'percent' => is_numeric($value) ? json_encode($value) : null,
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) ? $value : null,
            'datetime' => preg_match('/^\d{4}-\d{2}-\d{2}T[\d:.]+Z$/', (string) $value) ? $value : null,
            default => "'" . strtr((string) $value, ['\\' => '\\\\', "'" => "\\'", "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . "'",
        };
        // the only unquoted values are those that were checked above, so nothing can be injected
        return $literal ?? throw new ConfigurationException('The value of the unique search property `' . $property . '` is not a valid ' . $type . '.');
    }

    /**
     * Convert the values of the active or delete rules
     *
     * @param mixed $rules
     * @return array<string, mixed>
     */
    private function normalizeRules(mixed $rules): array
    {
        $normalized = [];
        foreach (is_array($rules) ? $rules : [] as $property => $value) {
            $normalized[$property] = $this->propertyValue($property, $value);
        }
        return $normalized;
    }

    /**
     * @param mixed $value
     * @return bool
     */
    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * Get the names of all the fields we need to compare
     *
     * @return array<int, string>
     */
    private function fieldNames(): array
    {
        $softDelete = $this->deleteRules['soft_delete'] ?? null;
        return array_values(array_unique(array_merge(
            ['Id'],
            array_keys($this->properties),
            array_keys($this->activeRules),
            array_keys(is_array($softDelete) ? $this->normalizeRules($softDelete) : [])
        )));
    }

    /**
     * Get the type of a field. Fails for a field that doesn't exist, which also
     * guarantees that only real field names end up in a query.
     *
     * @param string $property
     * @return string
     * @throws SyncModelToCrmException
     */
    private function fieldType(string $property): string
    {
        $name = strtolower($property);
        $this->fieldTypes ??= $this->describe();
        if (!isset($this->fieldTypes[$name])) {
            // it could be a new field
            $this->fieldTypes = $this->describe(true);
        }
        return $this->fieldTypes[$name] ?? throw new CrmApiException(
            'The Salesforce object ' . $this->apiObject() . ' has no field `' . $property . '`, or the user has no access to it.',
            400
        );
    }

    /**
     * Get the field types of the object, and cache them for a day
     *
     * @param bool $refresh
     * @return array<string, string>
     * @throws SyncModelToCrmException
     */
    private function describe(bool $refresh = false): array
    {
        $object = $this->apiObject();
        $key = $this->cacheKey('fields:' . $object);
        $types = $refresh ? null : Cache::get($key);
        if (is_array($types)) {
            return $types;
        }

        $types = [];
        foreach ($this->request('describe', 'GET', 'sobjects/' . $object . '/describe')['fields'] ?? [] as $field) {
            $types[strtolower($field['name'])] = $field['type'];
        }
        Cache::put($key, $types, 86400);
        return $types;
    }

    /**
     * Add the lower case `id` that the package works with
     *
     * @param array $record
     * @return array
     */
    private function record(array $record): array
    {
        if (empty($record['Id'])) {
            throw new CrmApiException('Salesforce returned a ' . $this->crmObjectType . ' without an id.');
        }
        return ['id' => $record['Id']] + $record;
    }

    /**
     * Get the Salesforce name of an object type
     *
     * @param string|null $objectType Defaults to the type of the model
     * @return string
     * @throws SyncModelToCrmException
     */
    private function apiObject(?string $objectType = null): string
    {
        $objectType ??= $this->crmObjectType;
        if (empty($objectType)) {
            throw new SyncModelToCrmException('Salesforce object type not set. First set the object type using the `setup` method.');
        }
        if (preg_match('/^[a-z]\w*__c$/i', $objectType)) {
            return $objectType;
        }
        return self::OBJECT_TYPES[strtolower($objectType)]
            ?? throw new ConfigurationException('Salesforce object type (' . $objectType . ') not supported.');
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireProperties(): void
    {
        if (empty($this->properties)) {
            throw new SyncModelToCrmException('Salesforce object properties not set. First set the properties using the `setup` method.');
        }
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireItem(): void
    {
        if (!$this->crmObjectItemLoaded()) {
            throw new SyncModelToCrmException('Salesforce object not loaded. First load the object using the `load` method.');
        }
    }

    // --------------------------------------------------------------
    // --- requests -------------------------------------------------
    // --------------------------------------------------------------

    /**
     * Send a request. Gets a new access token if the current one has expired.
     *
     * @param string $action Used in the error message
     * @param string $method
     * @param string $path
     * @param array $options
     * @return array Empty if there is no content
     * @throws SyncModelToCrmException
     */
    private function request(string $action, string $method, string $path, array $options = []): array
    {
        $version = config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.api_version') ?: 'v68.0';
        $subject = $action . ' the ' . $this->crmObjectType;

        for ($attempt = 1; ; $attempt++) {
            $token = $this->accessToken($attempt > 1);
            [$status, $body] = $this->send($subject, $method, $token['host'] . '/services/data/' . $version . '/' . $path, [
                'headers' => ['Authorization' => 'Bearer ' . $token['token'], 'Accept' => 'application/json'],
            ] + $options);
            if ($status !== 401 || $attempt > 1 || !empty($this->envConf['access_token'])) {
                break;
            }
            $this->logger->infoMid('The access token has expired. Requesting a new one.');
        }

        if ($status === 204) {
            return [];
        }
        $json = json_decode($body, true);
        if ($status >= 200 && $status < 300 && is_array($json)) {
            return $json;
        }
        throw $this->apiException($subject, $status, $body);
    }

    /**
     * Get the access token, with the host to use it on. Uses the OAuth 2.0 client credentials
     * flow, unless there is a fixed token in the config.
     *
     * @param bool $refresh
     * @return array{token: string, host: string}
     * @throws SyncModelToCrmException
     */
    private function accessToken(bool $refresh = false): array
    {
        if (!empty($this->envConf['access_token'])) {
            return ['token' => $this->envConf['access_token'], 'host' => $this->loginHost];
        }

        $key = $this->cacheKey('token');
        if (!$refresh && is_string($cached = Cache::get($key))) {
            try {
                return json_decode(Crypt::decryptString($cached), true, 512, JSON_THROW_ON_ERROR);
            } catch (DecryptException | \JsonException) {
                // the app key has changed, so get a new token
            }
        }

        [$status, $body] = $this->send('log in', 'POST', $this->loginHost . '/services/oauth2/token', [
            'form_params' => [
                'grant_type' => 'client_credentials',
                'client_id' => $this->envConf['client_id'],
                'client_secret' => $this->envConf['client_secret'],
            ],
        ]);
        $json = json_decode($body, true);
        if ($status !== 200 || empty($json['access_token'])) {
            throw $this->apiException('log in', $status, $body);
        }

        $token = ['token' => $json['access_token'], 'host' => $this->host($json['instance_url'] ?? null) ?? $this->loginHost];
        // a token stays valid for as long as the session settings in Salesforce allow. If that's
        // shorter than this, the first rejected request gets a new one
        Cache::put($key, Crypt::encryptString(json_encode($token)), 3600);
        return $token;
    }

    /**
     * @param string $subject Used in the error message
     * @param string $method
     * @param string $url
     * @param array $options
     * @return array{0: int, 1: string} The status and body
     * @throws SyncModelToCrmException
     */
    private function send(string $subject, string $method, string $url, array $options): array
    {
        if (!$this->connected()) {
            throw new SyncModelToCrmException('Salesforce API not connected. Connect first using the `connect` method.');
        }
        try {
            $response = $this->client->request($method, $url, $options);
            return [$response->getStatusCode(), (string) $response->getBody()];
        } catch (GuzzleException $e) {
            throw new CrmApiException('Salesforce could not ' . $subject . '. Status: no response.', 0, null, $e);
        }
    }

    /**
     * Create an exception without any personal data in its message
     *
     * @param string $subject
     * @param int $status
     * @param string $body
     * @return CrmApiException
     */
    private function apiException(string $subject, int $status, string $body): CrmApiException
    {
        $codes = $this->errorCodes($body);
        $json = json_decode($body, true);
        $this->logger->errorLow('Salesforce response: ' . ($json[0]['message'] ?? $json['error_description'] ?? 'none'));

        return new CrmApiException(
            'Salesforce could not ' . $subject . '. Status: ' . $status . ($codes ? ', code: ' . implode(', ', $codes) : '') . '.',
            $status,
            $body,
            null,
            array_intersect($codes, self::TEMPORARY_ERRORS) ? true : null
        );
    }

    /**
     * Get the error codes from [{"errorCode": "...", "message": "..."}], or {"error": "..."} after a failed login
     *
     * @param string|null $body
     * @return array<int, string>
     */
    private function errorCodes(?string $body): array
    {
        $json = json_decode((string) $body, true);
        if (!is_array($json)) {
            return [];
        }
        $codes = isset($json['error']) ? [$json['error']] : array_column(array_filter($json, 'is_array'), 'errorCode');
        // codes only, never free text
        return array_values(array_filter($codes, fn ($code) => is_string($code) && preg_match('/^\w+$/', $code)));
    }

    /**
     * Different credentials never share a cache entry
     *
     * @param string $name
     * @return string
     */
    private function cacheKey(string $name): string
    {
        return 'sync_modeltocrm:salesforce:' . hash('sha256', json_encode([
            $this->loginHost,
            $this->envConf['client_id'] ?? null,
            $this->envConf['client_secret'] ?? null,
            $this->envConf['access_token'] ?? null,
        ])) . ':' . $name;
    }
}
