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

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonSerializable;
use Stringable;
use UnitEnum;

/**
 * Pipedrive provider
 *
 * Uses version 2 of the API, because the v1 endpoints of these objects are out of support since
 * August 2026. The official PHP client isn't used, as it doesn't support Guzzle 8.
 *
 * @link https://developers.pipedrive.com/docs/api/v1
 * @link https://pipedrive.readme.io/docs/pipedrive-api-v2-migration-guide
 */
class PipedriveController implements CrmControllerInterface, SupportsRestore
{
    use InteractsWithCrm;

    private const PROVIDER = 'pipedrive';

    /**
     * The supported object types with their API path. `contact` and `company` are
     * accepted too, so that a model can share its object type with HubSpot.
     */
    private const OBJECT_TYPES = [
        'person'       => 'persons',
        'contact'      => 'persons',
        'organization' => 'organizations',
        'company'      => 'organizations',
        'deal'         => 'deals',
        'product'      => 'products',
    ];

    /**
     * The properties that can be searched, with their name in the search API. Custom fields can too.
     */
    private const SEARCH_FIELDS = [
        'persons'       => ['email' => 'email', 'phone' => 'phone', 'name' => 'name'],
        'organizations' => ['name' => 'name', 'address' => 'address'],
        'deals'         => ['title' => 'title'],
        'products'      => ['code' => 'code', 'name' => 'name'],
    ];

    /**
     * Pipedrive has no association API, a record refers to another one with a field: [from => [to => field]]
     */
    private const ASSOCIATION_FIELDS = [
        'persons' => ['organizations' => 'org_id'],
        'deals'   => ['organizations' => 'org_id', 'persons' => 'person_id'],
    ];

    // Pipedrive rejects numeric strings for these fields, but Laravel returns them for e.g. a `decimal` cast
    private const INTEGER_FIELDS = [
        'owner_id', 'org_id', 'person_id', 'pipeline_id', 'stage_id', 'visible_to', 'probability', 'industry',
        'annual_revenue', 'employee_count', 'channel', 'category', 'billing_frequency_cycles',
    ];
    private const NUMBER_FIELDS = ['value', 'tax'];
    private const DATE_FIELDS = ['expected_close_date', 'birthday'];
    private const ADDRESS_FIELDS = ['address', 'postal_address'];

    // Convenience properties for the primary item of a list
    private const LIST_FIELDS = ['email' => 'emails', 'phone' => 'phones'];

    /**
     * The http client
     *
     * @var ClientInterface|null
     */
    public $client;

    /**
     * The properties to sync, by their Pipedrive name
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
     * The object type, e.g. person, organization, deal or product
     *
     * @var string|null
     */
    private $crmObjectType;

    /**
     * Connect to the Pipedrive API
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
            throw new ConfigurationException('Pipedrive environment configuration not found for `' . $environment . '`.');
        }

        // handled like a rejected token, so that a missing token doesn't stop models from being saved
        if (empty($envConf['access_token'])) {
            throw new CrmApiException('No Pipedrive access token configured for the `' . $environment . '` environment.', 401);
        }

        $this->client = $this->httpClient([
            'base_uri' => ($this->host($envConf['baseuri'] ?? null) ?? 'https://api.pipedrive.com') . '/api/v2/',
            'headers' => ['x-api-token' => $envConf['access_token'], 'Accept' => 'application/json'],
            'http_errors' => false,
            // Guzzle would send the token header along to another host
            'allow_redirects' => false,
        ]);
        $this->logger->infoLow('CRM client created for the `' . $environment . '` environment.');
        return $this;
    }

    /**
     * Disconnect from the Pipedrive API
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->client = null;
        $this->logger->infoLow('Client disconnected.');
    }

    /**
     * Check if the Pipedrive API is connected
     *
     * @return bool
     */
    public function connected(): bool
    {
        return !is_null($this->client);
    }

    /**
     * Setup the property mappings for the Pipedrive object
     *
     * @param Model $model
     * @param array $mapping
     * @return self
     * @throws SyncModelToCrmException
     */
    public function setup(Model $model, array $mapping): self
    {
        $this->crmObjectType = CrmObjectType::resolve($model, self::PROVIDER);

        // set the properties - only log their names, as the values can be personal data
        $this->properties = [];
        foreach ($mapping as $localProperty => $crmProperty) {
            $this->properties[$crmProperty] = $this->propertyValue(
                $crmProperty,
                $model->{$localProperty},
                $this->isDateAttribute($model, $localProperty)
            );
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
     * Load data from the Pipedrive API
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
        $path = $this->apiPath();

        // flush the object
        $this->crmObjectFlush();
        $this->crmObjectItemFlush();

        // (1) load the record by its id
        if (!empty($crmObjectPrimaryKey)) {
            $this->logger->infoMid('Loading ' . $this->crmObjectType . ' by id: ' . $crmObjectPrimaryKey);
            try {
                $record = $this->request('load', 'GET', $path . '/' . rawurlencode($crmObjectPrimaryKey))['data'];
                // a deleted record exists for another 30 days
                if (empty($record['is_deleted'])) {
                    $this->crmObjectItem = $record;
                    return $this;
                }
            } catch (CrmApiException $e) {
                if ($e->getStatusCode() !== 404) {
                    throw $e;
                }
            }
            $this->logger->warningMid('CRM record ' . $crmObjectPrimaryKey . ' does not exist (any more). Searching for it instead.');
        }

        // (2) search for it by the unique filters
        // An empty filter value must never be searched for, as it could match an unrelated record
        foreach ($searchFilters as $property => $value) {
            $searchFilters[$property] = $this->propertyValue($property, $value);
        }
        if (empty($searchFilters) || array_filter($searchFilters, fn ($value) => $this->isEmpty($value))) {
            $this->logger->warningMid('No search done, because there are no unique search filters or one of their values is empty.');
            return $this;
        }

        $this->crmObjectItem = $this->search($path, $searchFilters);
        return $this;
    }

    /**
     * Create a new record in the Pipedrive API
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function create(): self
    {
        $this->logger->infoMid('Create new record...');
        $path = $this->apiPath();
        $this->requireProperties();
        $this->crmObjectItemFlush();

        // the active rules don't apply to a soft deleted model
        $properties = array_merge($this->properties, $this->modelTrashed ? [] : $this->activeRules);
        $properties = array_filter($properties, fn ($value) => !$this->isEmpty($value));

        // Pipedrive wants both names of a new person, but one of them can be empty
        if ($path === 'persons' && !isset($properties['name']) && (isset($properties['first_name']) || isset($properties['last_name']))) {
            $properties += ['first_name' => '', 'last_name' => ''];
        }

        $this->crmObjectItem = $this->request('create', 'POST', $path, ['json' => $this->payload($properties)])['data'];
        $this->logger->infoLow('Record created. Id: ' . $this->crmObjectItem['id']);
        return $this;
    }

    /**
     * Update a record in the Pipedrive API. Only sends the properties that are different in Pipedrive.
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
     * Update a record in the Pipedrive API and apply the active rules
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
     * Delete a record in the Pipedrive API
     * Use the delete rules to determine the action to take. A rule that is `false` or not set disables it.
     *
     * @param bool $soft true: apply the `soft_delete` properties, false: delete the record
     * @return self
     * @throws SyncModelToCrmException
     */
    public function delete(bool $soft = true): self
    {
        $this->logger->infoMid('Deleting record...');
        $path = $this->apiPath();
        $this->requireItem();

        $rule = $this->deleteRules[$soft ? 'soft_delete' : 'hard_delete'] ?? null;
        if (empty($rule)) {
            $this->logger->infoMid('The ' . ($soft ? 'soft' : 'hard') . ' delete rule is disabled or not set. Skipping.');
            return $this;
        }

        if ($soft) {
            if (!is_array($rule)) {
                throw new ConfigurationException('The Pipedrive `soft_delete` rule must be `false` or an array of properties.');
            }
            return $this->patch($this->normalizeRules($rule));
        }

        $this->request('delete', 'DELETE', $path . '/' . $this->crmObjectItem['id']);
        $this->crmObjectItemFlush();
        $this->logger->infoLow('Record deleted.');
        return $this;
    }

    /**
     * Associate the loaded record with another one, by setting the field that refers to it.
     * Such a field holds a single record, so it replaces the current association.
     *
     * @param string $toObjectType The object type to associate to, e.g. person or organization
     * @param string $toObjectId The object id to associate to (PK)
     * @param array $associationSpec Optional field names, e.g. [['field' => 'org_id']]. Use it for a custom field.
     * @return self
     * @throws SyncModelToCrmException
     */
    public function associate(string $toObjectType, string $toObjectId, array $associationSpec = []): self
    {
        $this->logger->infoMid('Process Associations...', [], $toObjectType);
        $this->requireItem();
        if (!ctype_digit($toObjectId)) {
            throw new SyncModelToCrmException('A Pipedrive object id must be a number.');
        }

        $fields = isset($associationSpec['field'])
            ? [$associationSpec['field']]
            : array_filter(array_column($associationSpec, 'field'));
        if (empty($fields)) {
            $default = self::ASSOCIATION_FIELDS[$this->apiPath()][$this->apiPath($toObjectType)] ?? null;
            if ($default === null) {
                throw new ConfigurationException(
                    'Pipedrive can not associate a ' . $this->crmObjectType . ' with a ' . $toObjectType . '. Define it on the other model, or set the `field` of a custom field.'
                );
            }
            $fields = [$default];
        }

        return $this->patch(array_fill_keys($fields, (int) $toObjectId));
    }

    // --------------------------------------------------------------
    // --- private helpers (not part of interface) ------------------
    // --------------------------------------------------------------

    /**
     * Find the first record that matches all the filters
     *
     * The search API takes one term, can't be told which custom field to search in, and only returns a
     * summary. So load the complete records it finds, and compare those with the filters.
     *
     * @param string $path
     * @param array $filters
     * @return array|null
     * @throws SyncModelToCrmException
     */
    private function search(string $path, array $filters): ?array
    {
        [$field, $term] = $this->searchTerm($path, $filters);
        $this->logger->infoMid('Searching for ' . $this->crmObjectType . ' by: ' . implode(', ', array_keys($filters)));

        $cursor = null;
        do {
            $response = $this->request('search', 'GET', $path . '/search', ['query' => array_filter([
                'term' => $term,
                'fields' => $field,
                'exact_match' => 'true',
                'limit' => 100,
                'cursor' => $cursor,
            ], fn ($value) => $value !== null)]);

            $ids = array_column(array_column($response['data']['items'] ?? [], 'item'), 'id');
            if (!empty($ids)) {
                $records = $this->request('load', 'GET', $path, ['query' => ['ids' => implode(',', $ids), 'limit' => 100]])['data'];
                $records = array_column($records, null, 'id');
                foreach ($ids as $id) {
                    if (isset($records[$id]) && empty($records[$id]['is_deleted']) && $this->matchesFilters($records[$id], $filters)) {
                        $this->crmObject = ['total' => 1, 'results' => [$records[$id]], 'paging' => null];
                        return $records[$id];
                    }
                }
            }
            $cursor = $response['additional_data']['next_cursor'] ?? null;
        } while (!empty($cursor));

        $this->crmObject = ['total' => 0, 'results' => [], 'paging' => null];
        return null;
    }

    /**
     * Pick the filter to search with
     *
     * @param string $path
     * @param array $filters
     * @return array{0: string, 1: string} The field and the term
     * @throws ConfigurationException
     */
    private function searchTerm(string $path, array $filters): array
    {
        foreach ($filters as $property => $value) {
            $field = $this->isCustomField($property) ? 'custom_fields' : (self::SEARCH_FIELDS[$path][$property] ?? null);
            $value = is_array($value) ? ($value['value'] ?? null) : $value;
            if ($field !== null && is_scalar($value)) {
                return [$field, (string) $value];
            }
        }
        throw new ConfigurationException(
            'Pipedrive can not search for a ' . $this->crmObjectType . ' by ' . implode(', ', array_keys($filters)) . '. Add one of these to `$syncModelCrmUniqueSearch`: ' . implode(', ', array_keys(self::SEARCH_FIELDS[$path])) . ' or a custom field.'
        );
    }

    /**
     * Does a record match all the filters? Ignores upper and lower case, like the search API does.
     *
     * @param array $record
     * @param array $filters
     * @return bool
     */
    private function matchesFilters(array $record, array $filters): bool
    {
        // a phone number can be formatted in many ways, so only compare its digits
        $normalize = fn ($value, string $property) => $property === 'phone' && preg_match('/\d/', (string) $value)
            ? preg_replace('/\D+/', '', (string) $value)
            : mb_strtolower(trim((string) $value));

        foreach ($filters as $property => $value) {
            if (isset(self::LIST_FIELDS[$property])) {
                $current = array_column($record[self::LIST_FIELDS[$property]] ?? [], 'value');
            } else {
                $current = [$this->currentValue($record, $property)];
            }
            $value = is_array($value) && isset($value['value']) ? $value['value'] : $value;
            $matches = array_filter($current, function ($item) use ($value, $property, $normalize) {
                $item = is_array($item) && isset($item['value']) ? $item['value'] : $item;
                return is_scalar($item) && is_scalar($value)
                    ? $normalize($item, $property) === $normalize($value, $property)
                    : $this->isSame($value, $item);
            });
            if (empty($matches)) {
                return false;
            }
        }
        return true;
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
        $path = $this->apiPath();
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
            if (!$this->isSame($value, $this->currentValue($this->crmObjectItem, $property))) {
                $changed[$property] = $value;
            }
        }
        if (empty($changed)) {
            $this->logger->infoMid('The CRM record is already up to date.');
            return $this;
        }

        $this->crmObjectItem = $this->request('update', 'PATCH', $path . '/' . $this->crmObjectItem['id'], [
            'json' => $this->payload($changed, $this->crmObjectItem),
        ])['data'];
        $this->logger->infoLow('Record updated. Properties: ' . implode(', ', array_keys($changed)));
        return $this;
    }

    /**
     * Convert the properties to a request body
     *
     * @param array<string, mixed> $properties
     * @param array $record The current record
     * @return array
     */
    private function payload(array $properties, array $record = []): array
    {
        $payload = [];
        foreach ($properties as $property => $value) {
            if ($this->isCustomField($property)) {
                $payload['custom_fields'][$property] = $value;
            } elseif (isset(self::LIST_FIELDS[$property])) {
                $list = self::LIST_FIELDS[$property];
                $payload[$list] = $this->replacePrimary($record[$list] ?? [], $value);
            } else {
                $payload[$property] = $value;
            }
        }
        return $payload;
    }

    /**
     * Replace the primary email or phone, and keep the others. The API replaces the complete list.
     *
     * If the new value is already in the list, it only becomes the primary one, and nothing is removed.
     * The record can be matched by a secondary email, so the primary one isn't always an old local value.
     *
     * @param array $items
     * @param string|null $value `null` to remove the primary one
     * @return array
     */
    private function replacePrimary(array $items, ?string $value): array
    {
        $label = 'work';
        $existing = null;
        foreach ($items as $item) {
            if ($value !== null && strcasecmp((string) $item['value'], $value) === 0) {
                $existing ??= $item;
            } elseif (!empty($item['primary'])) {
                $label = $item['label'] ?? $label;
            }
        }
        $label = $existing['label'] ?? $label;

        $others = [];
        foreach ($items as $item) {
            $isValue = $value !== null && strcasecmp((string) $item['value'], $value) === 0;
            if (!$isValue && (empty($item['primary']) || $existing !== null)) {
                $others[] = ['value' => $item['value'], 'label' => $item['label'] ?? 'work', 'primary' => false];
            }
        }
        if ($value !== null) {
            return [['value' => $value, 'label' => $label, 'primary' => true], ...$others];
        }
        if (!empty($others)) {
            $others[0]['primary'] = true;
        }
        return $others;
    }

    /**
     * Get the value of a property from a record
     *
     * @param array $record
     * @param string $property
     * @return mixed
     */
    private function currentValue(array $record, string $property): mixed
    {
        if ($this->isCustomField($property)) {
            return $record['custom_fields'][$property] ?? null;
        }
        if (isset(self::LIST_FIELDS[$property])) {
            foreach ($record[self::LIST_FIELDS[$property]] ?? [] as $item) {
                if (!empty($item['primary'])) {
                    return $item['value'];
                }
            }
            return null;
        }
        return $record[$property] ?? null;
    }

    /**
     * Is a local value the same as the one in Pipedrive? Extra keys in Pipedrive are
     * ignored, because it adds e.g. the city and country to an address.
     *
     * @param mixed $local
     * @param mixed $remote
     * @return bool
     */
    private function isSame(mixed $local, mixed $remote): bool
    {
        if ($this->isEmpty($local) || $this->isEmpty($remote)) {
            return $this->isEmpty($local) && $this->isEmpty($remote);
        }
        if (is_array($local)) {
            if (!is_array($remote)) {
                return false;
            }
            if (array_is_list($local)) {
                // the order of e.g. label ids has no meaning
                if (count($local) !== count($remote)) {
                    return false;
                }
                if (count(array_filter($local, 'is_scalar')) === count($local) && count(array_filter($remote, 'is_scalar')) === count($remote)) {
                    sort($local);
                    sort($remote);
                }
            }
            foreach ($local as $key => $value) {
                if (!$this->isSame($value, $remote[$key] ?? null)) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($remote)) {
            return false;
        }
        if (is_bool($local) || is_bool($remote)) {
            return $local === $remote;
        }
        // 12.50 and 12.5 are the same number, but the strings "007" and "7" are not the same
        return is_string($local) ? $local === (string) $remote : is_numeric($remote) && (float) $local === (float) $remote;
    }

    /**
     * Convert a local value to what Pipedrive expects. It's strict about types, so numbers and booleans
     * keep their type.
     *
     * @param string $property
     * @param mixed $value
     * @param bool $isDate Is it a date without a time?
     * @return mixed
     */
    private function propertyValue(string $property, mixed $value, bool $isDate = false): mixed
    {
        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        $value = match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            // a datetime is always UTC, without fractional seconds
            $value instanceof DateTimeInterface => $isDate || in_array($property, self::DATE_FIELDS, true)
                ? $value->format('Y-m-d')
                : DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            $value instanceof JsonSerializable => $value->jsonSerialize(),
            $value instanceof Stringable => (string) $value,
            is_object($value) => (array) $value,
            default => $value,
        };

        if (is_numeric($value) && in_array($property, self::INTEGER_FIELDS, true)) {
            return (int) round((float) $value);
        }
        if (is_numeric($value) && in_array($property, self::NUMBER_FIELDS, true)) {
            return (float) $value;
        }
        if ($value !== null && isset(self::LIST_FIELDS[$property])) {
            if (!is_scalar($value)) {
                throw new ConfigurationException('The Pipedrive property `' . $property . '` takes a single value. Use `' . self::LIST_FIELDS[$property] . '` for a list.');
            }
            return (string) $value;
        }
        if (is_string($value) && $value !== '' && in_array($property, self::ADDRESS_FIELDS, true)) {
            return ['value' => $value];
        }
        return $value;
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
     * Custom fields have a hash of 40 characters as their name
     *
     * @param string $property
     * @return bool
     */
    private function isCustomField(string $property): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $property) === 1;
    }

    /**
     * Get the API path of an object type
     *
     * @param string|null $objectType Defaults to the type of the model
     * @return string
     * @throws SyncModelToCrmException
     */
    private function apiPath(?string $objectType = null): string
    {
        $objectType ??= $this->crmObjectType;
        if (empty($objectType)) {
            throw new SyncModelToCrmException('Pipedrive object type not set. First set the object type using the `setup` method.');
        }
        return self::OBJECT_TYPES[$objectType]
            ?? throw new ConfigurationException('Pipedrive object type (' . $objectType . ') not supported.');
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireProperties(): void
    {
        if (empty($this->properties)) {
            throw new SyncModelToCrmException('Pipedrive object properties not set. First set the properties using the `setup` method.');
        }
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireItem(): void
    {
        if (!$this->crmObjectItemLoaded()) {
            throw new SyncModelToCrmException('Pipedrive object not loaded. First load the object using the `load` method.');
        }
    }

    /**
     * Send a request. The exception message has no personal data, so it never includes the url or response.
     *
     * @param string $action Used in the error message
     * @param string $method
     * @param string $path
     * @param array $options
     * @return array{data: array}
     * @throws SyncModelToCrmException
     */
    private function request(string $action, string $method, string $path, array $options = []): array
    {
        if (!$this->connected()) {
            throw new SyncModelToCrmException('Pipedrive API not connected. Connect first using the `connect` method.');
        }

        $message = 'Pipedrive could not ' . $action . ' the ' . $this->crmObjectType . '.';
        try {
            $response = $this->client->request($method, $path, $options);
            $body = (string) $response->getBody();
        } catch (GuzzleException $e) {
            throw $this->noResponse($message, $e);
        }

        $status = $response->getStatusCode();
        $json = json_decode($body, true);
        if ($status >= 200 && $status < 300 && ($json['success'] ?? false) === true && is_array($json['data'] ?? null)) {
            return $json;
        }

        $error = $json['error'] ?? null;
        $this->logger->errorLow('Pipedrive response: ' . (is_string($error) ? $error : 'none'));
        throw new CrmApiException($message . ' Status: ' . $status . '.', $status, $body);
    }
}
