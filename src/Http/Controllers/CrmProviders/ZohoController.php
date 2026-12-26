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
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Stringable;
use UnitEnum;

/**
 * Zoho CRM provider, for version 8 of the API
 *
 * @link https://www.zoho.com/crm/developer/docs/api/v8/
 */
class ZohoController implements CrmControllerInterface, SupportsRestore
{
    use InteractsWithCrm;

    private const PROVIDER = 'zohocrm';

    /**
     * The supported object types (in lower case) with their Zoho module. Some have the name that other
     * CRM's use, so that a model can share its object type. Other modules work with their API name.
     */
    private const MODULES = [
        'contact'      => 'Contacts',
        'person'       => 'Contacts',
        'account'      => 'Accounts',
        'company'      => 'Accounts',
        'organization' => 'Accounts',
        'lead'         => 'Leads',
        'deal'         => 'Deals',
        'opportunity'  => 'Deals',
        'case'         => 'Cases',
        'ticket'       => 'Cases',
        'product'      => 'Products',
        'vendor'       => 'Vendors',
    ];

    private const NUMBER_TYPES = ['integer', 'double', 'currency', 'decimal', 'percent'];
    private const LOOKUP_TYPES = ['lookup', 'ownerlookup', 'userlookup'];

    // The most fields that can be requested at once
    private const MAX_FIELDS = 50;

    // The most records to compare after a search that isn't exact
    private const MAX_CANDIDATES = 200;

    // Only these are solved by a new token. A missing scope is a 401 too, and new tokens are limited
    private const TOKEN_ERRORS = ['INVALID_TOKEN', 'INVALID_OAUTHTOKEN', 'AUTHENTICATION_FAILURE'];

    // Too many logins, which Zoho allows again after some minutes
    private const TEMPORARY_ERRORS = ['Access Denied', 'access_denied'];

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
     * The scheme and host of Zoho Accounts
     *
     * @var string
     */
    private $loginHost = '';

    /**
     * The fields of the module, by their API name
     *
     * @var array<string, array{type: string, module: string|null, custom: bool}>|null
     */
    private $fields = null;

    /**
     * The properties to sync, by their Zoho field name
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
     * The object type, e.g. contact, account, lead, deal or the API name of a custom module
     *
     * @var string|null
     */
    private $crmObjectType;

    /**
     * Connect to the Zoho CRM API. The access token is only requested with the first request.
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
            throw new ConfigurationException('Zoho environment configuration not found for `' . $environment . '`.');
        }

        // handled like rejected credentials, so that missing ones don't stop models from being saved
        $host = $this->host($envConf['baseuri'] ?? null);
        if ($host === null || empty($envConf['client_id']) || empty($envConf['client_secret']) || empty($envConf['refresh_token'])) {
            throw new CrmApiException('No Zoho url and credentials configured for the `' . $environment . '` environment.', 401);
        }

        $this->envConf = $envConf;
        $this->loginHost = $host;
        $this->client = $this->httpClient(['http_errors' => false, 'allow_redirects' => false]);
        $this->logger->infoLow('CRM client created for the `' . $environment . '` environment.');
        return $this;
    }

    /**
     * Disconnect from the Zoho CRM API
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->client = null;
        $this->logger->infoLow('Client disconnected.');
    }

    /**
     * Check if the Zoho CRM API is connected
     *
     * @return bool
     */
    public function connected(): bool
    {
        return !is_null($this->client);
    }

    /**
     * Setup the property mappings for the Zoho module
     *
     * @param Model $model
     * @param array $mapping
     * @return self
     * @throws SyncModelToCrmException
     */
    public function setup(Model $model, array $mapping): self
    {
        $this->crmObjectType = CrmObjectType::resolve($model, self::PROVIDER);
        $this->fields = null;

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
     * Load data from the Zoho CRM API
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
        $module = $this->module();

        // flush the object
        $this->crmObjectFlush();
        $this->crmObjectItemFlush();

        // (1) load the record by its id
        if (!empty($crmObjectPrimaryKey)) {
            $this->logger->infoMid('Loading ' . $this->crmObjectType . ' by id: ' . $crmObjectPrimaryKey);
            $this->crmObjectItem = $this->find($crmObjectPrimaryKey, $this->fieldNames());
            if ($this->crmObjectItemLoaded()) {
                return $this;
            }
            $this->logger->warningMid('CRM record ' . $crmObjectPrimaryKey . ' does not exist (any more). Searching for it instead.');
        }

        // (2) search for it by the unique filters
        // An empty filter value must never be searched for, as it could match an unrelated record
        $filters = [];
        foreach ($searchFilters as $property => $value) {
            $filters[$property] = $this->propertyValue($property, $value);
            if ($this->isEmpty($filters[$property])) {
                $filters = [];
                break;
            }
        }
        if (empty($filters)) {
            $this->logger->warningMid('No search done, because there are no unique search filters or one of their values is empty.');
            return $this;
        }

        $this->logger->infoMid('Searching for ' . $this->crmObjectType . ' by: ' . implode(', ', array_keys($filters)));
        $where = '';
        foreach ($filters as $property => $value) {
            $condition = $this->coqlCondition($property, $value);
            // Zoho wants every pair of conditions in brackets: ((a and b) and c)
            $where = $where === '' ? $condition : '(' . $where . ' and ' . $condition . ')';
        }
        $fields = array_values(array_unique(array_merge($this->fieldNames(), array_keys($filters))));
        $response = $this->request('search', 'POST', 'coql', ['json' => [
            'select_query' => 'select ' . implode(', ', $fields) . ' from ' . $module . ' where ' . $where
                . ' order by id asc limit ' . self::MAX_CANDIDATES,
        ]]);

        // the query can match more than we asked for, so compare the values ourselves
        $records = array_values(array_filter($this->records($response), function (array $record) use ($filters) {
            foreach ($filters as $property => $value) {
                if (!$this->isSame($property, $value, $record[$property] ?? null, true)) {
                    return false;
                }
            }
            return true;
        }));
        if (empty($records) && !empty($response['info']['more_records'])) {
            throw new CrmApiException('Too many similar Zoho records to find the ' . $this->crmObjectType . '. Use a more specific unique search property.');
        }

        $this->crmObject = ['total' => count($records), 'results' => $records, 'paging' => null];
        $this->crmObjectItem = $records[0] ?? null;
        return $this;
    }

    /**
     * Create a new record in the Zoho CRM API
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function create(): self
    {
        $this->logger->infoMid('Create new record...');
        $module = $this->module();
        $this->requireProperties();
        $this->crmObjectItemFlush();

        // the active rules don't apply to a soft deleted model
        $properties = array_merge($this->properties, $this->modelTrashed ? [] : $this->activeRules);
        $properties = array_filter($properties, fn ($value) => !$this->isEmpty($value));

        $response = $this->request('create', 'POST', $module, ['json' => ['data' => [(object) $properties]]]);
        $id = $response['data'][0]['details']['id'] ?? null;
        if (empty($id)) {
            throw new CrmApiException('Zoho returned no id for the new ' . $this->crmObjectType . '.');
        }

        // the response only has the id
        $this->crmObjectItem = ['id' => (string) $id] + $properties;
        $this->logger->infoLow('Record created. Id: ' . $id);
        return $this;
    }

    /**
     * Update a record in the Zoho CRM API. Only sends the properties that are different in Zoho.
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
     * Update a record in the Zoho CRM API and apply the active rules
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
     * Delete a record in the Zoho CRM API
     * Use the delete rules to determine the action to take. A rule that is `false` or not set disables it.
     *
     * @param bool $soft true: apply the `soft_delete` properties, false: delete the record
     * @return self
     * @throws SyncModelToCrmException
     */
    public function delete(bool $soft = true): self
    {
        $this->logger->infoMid('Deleting record...');
        $module = $this->module();
        $this->requireItem();

        $rule = $this->deleteRules[$soft ? 'soft_delete' : 'hard_delete'] ?? null;
        if (empty($rule)) {
            $this->logger->infoMid('The ' . ($soft ? 'soft' : 'hard') . ' delete rule is disabled or not set. Skipping.');
            return $this;
        }

        if ($soft) {
            if (!is_array($rule)) {
                throw new ConfigurationException('The Zoho `soft_delete` rule must be `false` or an array of properties.');
            }
            return $this->patch($this->normalizeRules($rule));
        }

        $this->request('delete', 'DELETE', $module . '/' . $this->crmObjectItem['id']);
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
     * @param array $associationSpec Optional field names, e.g. [['field' => 'Reseller']]
     * @return self
     * @throws SyncModelToCrmException
     */
    public function associate(string $toObjectType, string $toObjectId, array $associationSpec = []): self
    {
        $this->logger->infoMid('Process Associations...', [], $toObjectType);
        $this->requireItem();

        $fields = isset($associationSpec['field'])
            ? [$associationSpec['field']]
            : array_values(array_filter(array_column($associationSpec, 'field')));
        if (empty($fields)) {
            $fields = [$this->lookupField($toObjectType)];
        }

        // the current value isn't always loaded, and a needless update could start automations in Zoho
        $missing = array_values(array_filter($fields, fn (string $field) => !array_key_exists($field, $this->crmObjectItem)));
        if (!empty($missing)) {
            $current = $this->find($this->crmObjectItem['id'], $missing);
            if ($current === null) {
                throw new CrmApiException('The Zoho ' . $this->crmObjectType . ' to associate does not exist.', 404);
            }
            $this->crmObjectItem += $current;
        }

        $properties = [];
        foreach ($fields as $field) {
            $properties[$field] = $this->propertyValue($field, $toObjectId);
        }
        return $this->patch($properties);
    }

    // --------------------------------------------------------------
    // --- private helpers (not part of interface) ------------------
    // --------------------------------------------------------------

    /**
     * Get a record by its id. Uses the list with an `ids` filter, because that has a clear answer
     * for a record that doesn't exist, and can include converted leads.
     *
     * @param string $id
     * @param array<int, string> $fields
     * @return array|null `null` if it doesn't exist
     * @throws SyncModelToCrmException
     */
    private function find(string $id, array $fields): ?array
    {
        $module = $this->module();
        $item = [];
        foreach (array_chunk($fields, self::MAX_FIELDS) as $chunk) {
            $query = ['ids' => $id, 'fields' => implode(',', $chunk)] + ($module === 'Leads' ? ['converted' => 'both'] : []);
            $records = array_filter(
                $this->records($this->request('load', 'GET', $module, ['query' => $query])),
                fn (array $record) => $record['id'] === $id
            );
            if (empty($records)) {
                return null;
            }
            $item += reset($records);
        }
        return $item;
    }

    /**
     * Get the records of a response. Zoho sends no content at all if there are none.
     *
     * @param array $response
     * @return array<int, array>
     * @throws CrmApiException
     */
    private function records(array $response): array
    {
        if ($response === []) {
            return [];
        }
        if (!is_array($response['data'] ?? null)) {
            throw new CrmApiException('Zoho returned an unexpected result for the ' . $this->crmObjectType . '.');
        }
        return array_map(function ($record) {
            if (empty($record['id'])) {
                throw new CrmApiException('Zoho returned a ' . $this->crmObjectType . ' without an id.');
            }
            return ['id' => (string) $record['id']] + $record;
        }, $response['data']);
    }

    /**
     * Send the properties that differ from the loaded record
     *
     * @param array<string, mixed> $properties
     * @return self
     * @throws SyncModelToCrmException
     */
    private function patch(array $properties): self
    {
        $module = $this->module();
        $this->requireItem();

        $clear = (bool) config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.clear_null_values', false);
        $changed = [];
        foreach ($properties as $property => $value) {
            if ($this->isEmpty($value)) {
                if (!$clear) {
                    continue;
                }
                $value = null;
            }
            if (!$this->isSame($property, $value, $this->crmObjectItem[$property] ?? null)) {
                $changed[$property] = $value;
            }
        }
        if (empty($changed)) {
            $this->logger->infoMid('The CRM record is already up to date.');
            return $this;
        }

        $this->request('update', 'PUT', $module . '/' . $this->crmObjectItem['id'], ['json' => ['data' => [$changed]]]);
        $this->crmObjectItem = array_merge($this->crmObjectItem, $changed);
        $this->logger->infoLow('Record updated. Properties: ' . implode(', ', array_keys($changed)));
        return $this;
    }

    /**
     * Is a local value the same as the one in Zoho?
     *
     * @param string $property
     * @param mixed $local
     * @param mixed $remote
     * @param bool $ignoreCase
     * @return bool
     */
    private function isSame(string $property, mixed $local, mixed $remote, bool $ignoreCase = false): bool
    {
        if ($this->isEmpty($local) || $this->isEmpty($remote)) {
            return $this->isEmpty($local) && $this->isEmpty($remote);
        }
        $type = $this->field($property)['type'];
        if ($type === 'boolean') {
            return $local === $remote;
        }
        if (in_array($type, self::NUMBER_TYPES, true)) {
            return is_numeric($local) && is_numeric($remote) && (float) $local === (float) $remote;
        }
        if (in_array($type, self::LOOKUP_TYPES, true)) {
            return (string) ($local['id'] ?? '') === (string) (is_array($remote) ? $remote['id'] ?? '' : $remote);
        }
        if ($type === 'datetime' && is_string($local) && is_string($remote)) {
            // Zoho returns the timezone of the user
            return strtotime($local) === strtotime($remote);
        }
        if (is_array($local) || is_array($remote)) {
            // the order of a multi-select picklist has no meaning
            $local = (array) $local;
            $remote = (array) $remote;
            sort($local);
            sort($remote);
            return $local === $remote;
        }
        $local = trim((string) $local);
        $remote = trim((string) $remote);
        return $ignoreCase ? mb_strtolower($local) === mb_strtolower($remote) : $local === $remote;
    }

    /**
     * Convert a local value to the type of the Zoho field
     *
     * @param string $property
     * @param mixed $value
     * @return mixed
     * @throws SyncModelToCrmException
     */
    private function propertyValue(string $property, mixed $value): mixed
    {
        $type = $this->field($property)['type'];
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
        if (is_object($value)) {
            $value = $value instanceof Stringable ? (string) $value : json_decode(json_encode($value), true);
        }
        if (in_array($type, self::LOOKUP_TYPES, true)) {
            return is_array($value) ? $value : ['id' => (string) $value];
        }
        if ($type === 'multiselectpicklist') {
            return array_map(
                fn ($item) => $item instanceof BackedEnum ? $item->value : $item,
                is_array($value) ? array_values($value) : explode(';', (string) $value)
            );
        }
        if (is_array($value)) {
            // subforms and other structured fields are sent as they are
            return in_array($type, ['text', 'textarea'], true) ? json_encode($value) : $value;
        }

        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => is_numeric($value) ? (int) round((float) $value) : $value,
            'double', 'currency', 'decimal', 'percent' => is_numeric($value) ? (float) $value : $value,
            default => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        };
    }

    /**
     * Convert a date to the format of Zoho, which has no milliseconds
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
                // let Zoho reject it
                return $value;
            }
        }
        return $value->format($type === 'date' ? 'Y-m-d' : 'Y-m-d\TH:i:sP');
    }

    /**
     * Write a condition of a COQL query.
     *
     * Zoho doesn't document how to escape a quote or backslash. So these are never sent: such a text is
     * searched by its longest part without them, and load() compares the complete value.
     *
     * @param string $property
     * @param mixed $value
     * @return string
     * @throws SyncModelToCrmException
     */
    private function coqlCondition(string $property, mixed $value): string
    {
        $type = $this->field($property)['type'];
        if ($type === 'boolean') {
            return $property . " = '" . ($value ? 'true' : 'false') . "'";
        }
        if (in_array($type, self::NUMBER_TYPES, true) || $type === 'bigint') {
            if (!is_numeric($value)) {
                // one odd value should only fail its own sync, but retrying doesn't help
                throw new CrmApiException('The value of the unique search property `' . $property . '` is not a number.', 400);
            }
            return $property . ' = ' . (is_string($value) ? trim($value) : json_encode($value));
        }
        if (in_array($type, self::LOOKUP_TYPES, true)) {
            $value = $value['id'] ?? '';
        }
        if (!is_string($value)) {
            throw new ConfigurationException('Zoho can not search by the property `' . $property . '` (' . $type . ').');
        }
        if (strpbrk($value, "'\\") === false) {
            return $property . " = '" . $value . "'";
        }

        $parts = array_map('trim', preg_split("/['\\\\]+/", $value));
        usort($parts, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        if ($parts[0] === '') {
            throw new CrmApiException('The value of the unique search property `' . $property . '` has no text to search for.', 400);
        }
        return $property . " like '%" . $parts[0] . "%'";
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
            array_keys($this->properties),
            array_keys($this->activeRules),
            array_keys(is_array($softDelete) ? $this->normalizeRules($softDelete) : [])
        )));
    }

    /**
     * Get a field of the module. Fails for a field that doesn't exist, which also
     * guarantees that only real field names end up in a query.
     *
     * @param string $property
     * @return array{type: string, module: string|null, custom: bool}
     * @throws SyncModelToCrmException
     */
    private function field(string $property): array
    {
        $this->fields ??= $this->describe();
        if (!isset($this->fields[$property])) {
            // it could be a new field
            $this->fields = $this->describe(true);
        }
        return $this->fields[$property] ?? throw new CrmApiException(
            'The Zoho module ' . $this->module() . ' has no field with the API name `' . $property . '`.',
            400
        );
    }

    /**
     * Get the lookup field that refers to another module. A standard field wins from custom ones.
     *
     * @param string $toObjectType
     * @return string
     * @throws SyncModelToCrmException
     */
    private function lookupField(string $toObjectType): string
    {
        $module = $this->module($toObjectType);
        $this->fields ??= $this->describe();
        $lookups = array_filter($this->fields, fn (array $field) => $field['type'] === 'lookup' && $field['module'] === $module);
        $standard = array_filter($lookups, fn (array $field) => !$field['custom']);

        $fields = array_keys($standard ?: $lookups);
        if (count($fields) !== 1) {
            throw new ConfigurationException(
                (empty($fields) ? 'No' : 'More than one') . ' Zoho lookup field from ' . $this->crmObjectType . ' to ' . $toObjectType
                    . '. Set the `field` in the association rule, or define it on the other model.'
            );
        }
        return $fields[0];
    }

    /**
     * Get the fields of the module, and cache them for a day
     *
     * @param bool $refresh
     * @return array<string, array{type: string, module: string|null, custom: bool}>
     * @throws SyncModelToCrmException
     */
    private function describe(bool $refresh = false): array
    {
        $module = $this->module();
        $key = $this->cacheKey('fields:' . $module);
        $fields = $refresh ? null : Cache::get($key);
        if (is_array($fields)) {
            return $fields;
        }

        $fields = [];
        $response = $this->request('describe', 'GET', 'settings/fields', ['query' => ['module' => $module, 'type' => 'all']]);
        foreach ($response['fields'] ?? [] as $field) {
            $fields[$field['api_name']] = [
                'type' => $field['data_type'],
                'module' => $field['lookup']['module']['api_name'] ?? null,
                'custom' => (bool) ($field['custom_field'] ?? false),
            ];
        }
        Cache::put($key, $fields, 86400);
        return $fields;
    }

    /**
     * Get the Zoho module of an object type
     *
     * @param string|null $objectType Defaults to the type of the model
     * @return string
     * @throws SyncModelToCrmException
     */
    private function module(?string $objectType = null): string
    {
        $objectType ??= $this->crmObjectType;
        if (empty($objectType)) {
            throw new SyncModelToCrmException('Zoho object type not set. First set the object type using the `setup` method.');
        }
        if (isset(self::MODULES[strtolower($objectType)])) {
            return self::MODULES[strtolower($objectType)];
        }
        // the API name of any other module
        if (preg_match('/^[A-Z]\w*$/', $objectType)) {
            return $objectType;
        }
        throw new ConfigurationException('Zoho object type (' . $objectType . ') not supported.');
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireProperties(): void
    {
        if (empty($this->properties)) {
            throw new SyncModelToCrmException('Zoho object properties not set. First set the properties using the `setup` method.');
        }
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireItem(): void
    {
        if (!$this->crmObjectItemLoaded()) {
            throw new SyncModelToCrmException('Zoho object not loaded. First load the object using the `load` method.');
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
        $version = config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.api_version') ?: 'v8';
        $subject = $action . ' the ' . $this->crmObjectType;

        for ($attempt = 1; ; $attempt++) {
            $token = $this->accessToken($attempt > 1);
            [$status, $body] = $this->send($subject, $method, $token['host'] . '/crm/' . $version . '/' . $path, [
                'headers' => ['Authorization' => 'Zoho-oauthtoken ' . $token['token'], 'Accept' => 'application/json'],
            ] + $options);
            if ($status !== 401 || $attempt > 1 || !array_intersect($this->errorCodes($body), self::TOKEN_ERRORS)) {
                break;
            }
            $this->logger->infoMid('The access token has expired. Requesting a new one.');
        }

        if ($status === 204) {
            return [];
        }
        $json = json_decode($body, true);
        // a failed record can have a successful status
        if ($status >= 200 && $status < 300 && is_array($json) && $json !== [] && empty($this->errorCodes($body))) {
            return $json;
        }
        throw $this->apiException($subject, $status, $body);
    }

    /**
     * Get the access token, with the host to use it on
     *
     * @param bool $refresh
     * @return array{token: string, host: string}
     * @throws SyncModelToCrmException
     */
    private function accessToken(bool $refresh = false): array
    {
        // a token is valid for an hour, so renew it a bit earlier
        return $this->cachedToken($this->cacheKey('token'), $refresh, function () {
            [$status, $body] = $this->send('log in', 'POST', $this->loginHost . '/oauth/v2/token', [
                'form_params' => [
                    'grant_type' => 'refresh_token',
                    'client_id' => $this->envConf['client_id'],
                    'client_secret' => $this->envConf['client_secret'],
                    'refresh_token' => $this->envConf['refresh_token'],
                ],
            ]);
            $json = json_decode($body, true);
            $host = $this->host($json['api_domain'] ?? null);
            if ($status !== 200 || empty($json['access_token']) || $host === null) {
                // Zoho reports a failed login with status 200
                throw $this->apiException('log in', $status === 200 ? 401 : $status, $body);
            }
            return ['token' => $json['access_token'], 'host' => $host];
        }, 3300);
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
            throw new SyncModelToCrmException('Zoho API not connected. Connect first using the `connect` method.');
        }
        try {
            $response = $this->client->request($method, $url, $options);
            return [$response->getStatusCode(), (string) $response->getBody()];
        } catch (GuzzleException $e) {
            throw $this->noResponse('Zoho could not ' . $subject . '.', $e);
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
        $this->logger->errorLow('Zoho response: ' . ($json['data'][0]['message'] ?? $json['message'] ?? $json['error_description'] ?? 'none'));

        return new CrmApiException(
            'Zoho could not ' . $subject . '. Status: ' . $status . ($codes ? ', code: ' . implode(', ', $codes) : '') . '.',
            $status,
            $body,
            null,
            array_intersect($codes, self::TEMPORARY_ERRORS) ? true : null
        );
    }

    /**
     * Get the error codes, which are in one of three places:
     * - {"code": "...", "status": "error"} for the request
     * - {"data": [{"code": "...", "status": "error"}]} for a record
     * - {"error": "..."} for a failed login
     *
     * @param string $body
     * @return array<int, string>
     */
    private function errorCodes(string $body): array
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return [];
        }
        $codes = [$json['error'] ?? null];
        foreach ([$json, $json['data'][0] ?? null] as $result) {
            if (is_array($result) && ($result['status'] ?? null) === 'error') {
                $codes[] = $result['code'] ?? 'UNKNOWN';
            }
        }
        // codes only, never free text
        return array_values(array_filter($codes, fn ($code) => is_string($code) && preg_match('/^(\w+|Access Denied)$/', $code)));
    }

    /**
     * Different credentials never share a cache entry
     *
     * @param string $name
     * @return string
     */
    private function cacheKey(string $name): string
    {
        return 'sync_modeltocrm:zohocrm:' . hash('sha256', json_encode([
            $this->loginHost,
            $this->envConf['client_id'],
            $this->envConf['client_secret'],
            $this->envConf['refresh_token'],
        ])) . ':' . $name;
    }
}
