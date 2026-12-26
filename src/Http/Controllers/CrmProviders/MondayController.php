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
use Illuminate\Support\Str;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Stringable;
use UnitEnum;

/**
 * monday.com provider, for the GraphQL API
 *
 * There are no fixed objects in monday.com: a record is an item on a board, and its properties are columns.
 * The config has the board of every object type.
 *
 * @link https://developer.monday.com/api-reference/
 */
class MondayController implements CrmControllerInterface, SupportsRestore
{
    use InteractsWithCrm;

    private const PROVIDER = 'monday';

    // Names that other CRM's use, so that a model can share its object type
    private const ALIASES = [
        'person'       => 'contact',
        'company'      => 'account',
        'organization' => 'account',
        'opportunity'  => 'deal',
    ];

    // The most items to compare after a search
    private const MAX_CANDIDATES = 100;

    // Errors that can go away by themselves, although their status suggests otherwise
    private const TEMPORARY_ERRORS = ['API_TEMPORARILY_BLOCKED', 'COMPLEXITY_BUDGET_EXHAUSTED', 'IDEMPOTENCY_CONFLICT'];

    // The item name is always the first column
    private const NAME = 'name';

    // Holds the original column values of an item. The `$` can't be part of a column id
    private const RAW = '$raw';

    private const ITEM_FIELDS = <<<'GRAPHQL'
        fragment itemFields on Item {
            id
            name
            state
            board { id }
            column_values(ids: $columns) {
                id
                type
                text
                value
                ... on CheckboxValue { checked }
                ... on DropdownValue { values { label } }
                ... on EmailValue { email label }
                ... on LinkValue { url url_text }
                ... on NumbersValue { number }
                ... on PhoneValue { phone country_short_name }
                ... on StatusValue { status: label }
                ... on BoardRelationValue { linked_item_ids }
            }
        }
        GRAPHQL;

    private const QUERY_COLUMNS = <<<'GRAPHQL'
        query ($board: [ID!]) {
            boards(ids: $board) { id columns { id type settings } }
        }
        GRAPHQL;

    private const QUERY_ITEM = <<<'GRAPHQL'
        query ($item: [ID!], $columns: [String!]) {
            items(ids: $item) { ...itemFields }
        }
        GRAPHQL . "\n" . self::ITEM_FIELDS;

    private const QUERY_SEARCH = <<<'GRAPHQL'
        query ($board: [ID!], $columns: [String!], $rules: [ItemsQueryRule!], $limit: Int!) {
            boards(ids: $board) {
                items_page(limit: $limit, query_params: { rules: $rules, operator: and }) {
                    cursor
                    items { ...itemFields }
                }
            }
        }
        GRAPHQL . "\n" . self::ITEM_FIELDS;

    private const QUERY_LINKS = <<<'GRAPHQL'
        query ($item: [ID!], $columns: [String!]) {
            items(ids: $item) {
                id
                column_values(ids: $columns) {
                    id
                    ... on BoardRelationValue { linked_item_ids linked_items { id board { id } } }
                }
            }
        }
        GRAPHQL;

    private const MUTATION_CREATE = <<<'GRAPHQL'
        mutation ($board: ID!, $name: String!, $values: JSON) {
            create_item(board_id: $board, item_name: $name, column_values: $values) { id }
        }
        GRAPHQL;

    private const MUTATION_UPDATE = <<<'GRAPHQL'
        mutation ($board: ID!, $item: ID!, $values: JSON!) {
            change_multiple_column_values(board_id: $board, item_id: $item, column_values: $values) { id }
        }
        GRAPHQL;

    private const MUTATION_DELETE = <<<'GRAPHQL'
        mutation ($item: ID!) {
            delete_item(item_id: $item) { id }
        }
        GRAPHQL;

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
     * @var string
     */
    private $host = '';

    /**
     * The columns of the board, by their id
     *
     * @var array<string, array{type: string, boards: array<int, string>, multiple: bool}>|null
     */
    private $columns = null;

    /**
     * The properties to sync, by their column id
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
     * The object type, e.g. contact, account, lead, deal or the id of a board
     *
     * @var string|null
     */
    private $crmObjectType;

    /**
     * Connect to the monday.com API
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
            throw new ConfigurationException('monday.com environment configuration not found for `' . $environment . '`.');
        }

        // handled like a rejected token, so that a missing one doesn't stop models from being saved
        if (empty($envConf['access_token'])) {
            throw new CrmApiException('No monday.com access token configured for the `' . $environment . '` environment.', 401);
        }

        $this->envConf = $envConf;
        $this->host = $this->host($envConf['baseuri'] ?? null) ?? 'https://api.monday.com';
        $this->client = $this->httpClient(['http_errors' => false, 'allow_redirects' => false]);
        $this->logger->infoLow('CRM client created for the `' . $environment . '` environment.');
        return $this;
    }

    /**
     * Disconnect from the monday.com API
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->client = null;
        $this->logger->infoLow('Client disconnected.');
    }

    /**
     * Check if the monday.com API is connected
     *
     * @return bool
     */
    public function connected(): bool
    {
        return !is_null($this->client);
    }

    /**
     * Setup the property mappings for the monday.com board
     *
     * @param Model $model
     * @param array $mapping
     * @return self
     * @throws SyncModelToCrmException
     */
    public function setup(Model $model, array $mapping): self
    {
        $this->crmObjectType = CrmObjectType::resolve($model, self::PROVIDER);
        $this->columns = null;

        // set the properties - only log their names, as the values can be personal data
        $this->properties = [];
        foreach ($mapping as $localProperty => $crmProperty) {
            $this->properties[$crmProperty] = $this->propertyValue(
                $crmProperty,
                $model->{$localProperty},
                $this->isDateAttribute($model, (string) $localProperty)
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
     * Load data from the monday.com API
     *
     * Only an item that really doesn't exist leaves the object item empty. Any other problem throws,
     * because treating it as "not found" would create a duplicate item.
     *
     * @param string|null $crmObjectPrimaryKey Best case, the key lookup object primary key (when already mapped)
     * @param array $searchFilters The filters to apply to find the specific crm object
     * @return self
     * @throws SyncModelToCrmException
     */
    public function load(?string $crmObjectPrimaryKey = null, array $searchFilters = []): self
    {
        $board = $this->boardId();

        // flush the object
        $this->crmObjectFlush();
        $this->crmObjectItemFlush();

        // (1) load the item by its id
        if (!empty($crmObjectPrimaryKey)) {
            $this->logger->infoMid('Loading ' . $this->crmObjectType . ' by id: ' . $crmObjectPrimaryKey);
            $items = $this->request('load', self::QUERY_ITEM, [
                'item' => [$crmObjectPrimaryKey],
                'columns' => $this->columnIds(),
            ])['items'] ?? throw $this->unexpected();
            $item = $items[0] ?? null;

            // an archived or deleted item can still be loaded, but not updated
            if ($item !== null && ($item['state'] ?? 'active') === 'active') {
                if ((string) ($item['board']['id'] ?? '') !== $board) {
                    // creating it again would result in a duplicate
                    throw new CrmApiException('monday.com item ' . $crmObjectPrimaryKey . ' was moved to another board.', 400);
                }
                $this->crmObjectItem = $this->item($item);
                return $this;
            }
            $this->logger->warningMid('CRM record ' . $crmObjectPrimaryKey . ' does not exist (any more). Searching for it instead.');
        }

        // (2) search for it by the unique filters
        // An empty filter value must never be searched for, as it could match an unrelated item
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
        $page = $this->request('search', self::QUERY_SEARCH, [
            'board' => [$board],
            'columns' => $this->columnIds(array_keys($filters)),
            'rules' => array_map(fn ($property, $value) => $this->searchRule($property, $value), array_keys($filters), $filters),
            'limit' => self::MAX_CANDIDATES,
        ])['boards'][0]['items_page'] ?? null;
        if (!is_array($page['items'] ?? null)) {
            throw $this->unexpected();
        }

        // the search also returns items that only contain the value, so compare the complete values ourselves
        $items = array_values(array_filter(array_map([$this, 'item'], $page['items']), function (array $item) use ($filters) {
            foreach ($filters as $property => $value) {
                if (!$this->isSame($property, $value, $item, true)) {
                    return false;
                }
            }
            return true;
        }));
        if (empty($items) && !empty($page['cursor'])) {
            throw new CrmApiException('Too many similar monday.com items to find the ' . $this->crmObjectType . '. Use a more specific unique search property.', 400);
        }

        // the lowest id first, so that it's always the same one
        usort($items, fn (array $a, array $b) => [strlen($a['id']), $a['id']] <=> [strlen($b['id']), $b['id']]);
        $this->crmObject = ['total' => count($items), 'results' => $items, 'paging' => null];
        $this->crmObjectItem = $items[0] ?? null;
        return $this;
    }

    /**
     * Create a new item in the monday.com API
     *
     * @return self
     * @throws SyncModelToCrmException
     */
    public function create(): self
    {
        $this->logger->infoMid('Create new record...');
        $board = $this->boardId();
        $this->requireProperties();
        $this->crmObjectItemFlush();

        // the active rules don't apply to a soft deleted model
        $properties = array_merge($this->properties, $this->modelTrashed ? [] : $this->activeRules);
        $properties = array_filter($properties, fn ($value) => !$this->isEmpty($value));

        if (!array_key_exists(self::NAME, $this->properties)) {
            throw new ConfigurationException('Every monday.com item needs a name. Map a local attribute to `name`.');
        }
        if (!isset($properties[self::NAME])) {
            throw new CrmApiException('monday.com could not create the ' . $this->crmObjectType . ', because its name is empty.', 400);
        }

        $values = [];
        foreach (array_diff_key($properties, [self::NAME => true]) as $property => $value) {
            $values[$property] = $this->columnValue($property, $value);
        }
        $data = $this->request('create', self::MUTATION_CREATE, [
            'board' => $board,
            'name' => $properties[self::NAME],
            'values' => json_encode((object) $values),
        ], 'create_item');
        $id = $data['create_item']['id'] ?? null;
        if (empty($id)) {
            throw new CrmApiException('monday.com returned no id for the new ' . $this->crmObjectType . '.');
        }

        // the response only has the id
        $this->crmObjectItem = ['id' => (string) $id] + $properties;
        $this->logger->infoLow('Record created. Id: ' . $id);
        return $this;
    }

    /**
     * Update an item in the monday.com API. Only sends the properties that are different in monday.com.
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
     * Update an item in the monday.com API and apply the active rules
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
     * Delete an item in the monday.com API
     * Use the delete rules to determine the action to take. A rule that is `false` or not set disables it.
     *
     * @param bool $soft true: apply the `soft_delete` properties, false: delete the item
     * @return self
     * @throws SyncModelToCrmException
     */
    public function delete(bool $soft = true): self
    {
        $this->logger->infoMid('Deleting record...');
        $this->requireItem();

        $rule = $this->deleteRules[$soft ? 'soft_delete' : 'hard_delete'] ?? null;
        if (empty($rule)) {
            $this->logger->infoMid('The ' . ($soft ? 'soft' : 'hard') . ' delete rule is disabled or not set. Skipping.');
            return $this;
        }

        if ($soft) {
            if (!is_array($rule)) {
                throw new ConfigurationException('The monday.com `soft_delete` rule must be `false` or an array of properties.');
            }
            return $this->patch($this->normalizeRules($rule));
        }

        $this->request('delete', self::MUTATION_DELETE, ['item' => $this->crmObjectItem['id']]);
        $this->crmObjectItemFlush();
        $this->logger->infoLow('Record deleted.');
        return $this;
    }

    /**
     * Associate the loaded item with another one, in the connect boards column that refers to its board.
     *
     * IMPORTANT: the local model is leading. The item's links to other items on the same board are
     * removed, except those in `$keepObjectIds`.
     *
     * @param string $toObjectType The object type to associate to, e.g. account or contact
     * @param string $toObjectId The object id to associate to (PK)
     * @param array $associationSpec Optional column ids, e.g. [['field' => 'connect_boards_1']]
     * @param array|null $keepObjectIds Other object ids that should stay associated. `null` to remove nothing.
     * @return self
     * @throws SyncModelToCrmException
     */
    public function associate(string $toObjectType, string $toObjectId, array $associationSpec = [], ?array $keepObjectIds = []): self
    {
        $this->logger->infoMid('Process Associations...', [], $toObjectType);
        $this->requireItem();
        $toBoard = $this->boardId($toObjectType);

        $columnIds = isset($associationSpec['field'])
            ? [$associationSpec['field']]
            : array_values(array_filter(array_column($associationSpec, 'field')));
        $columnIds = $columnIds ?: [$this->linkColumn($toObjectType)];
        foreach ($columnIds as $columnId) {
            if ($this->column($columnId)['type'] !== 'board_relation') {
                throw new ConfigurationException('The monday.com column `' . $columnId . '` is not a connect boards column.');
            }
        }

        $item = $this->request('load', self::QUERY_LINKS, [
            'item' => [$this->crmObjectItem['id']],
            'columns' => $columnIds,
        ])['items'][0] ?? throw $this->unexpected();
        $current = array_column($item['column_values'] ?? [], null, 'id');

        $properties = [];
        foreach ($columnIds as $columnId) {
            $linked = array_map('strval', $current[$columnId]['linked_item_ids'] ?? []);
            $this->crmObjectItem[$columnId] = $linked;

            if (!$this->column($columnId)['multiple']) {
                $properties[$columnId] = [$toObjectId];
                continue;
            }

            $boards = [];
            foreach ($current[$columnId]['linked_items'] ?? [] as $linkedItem) {
                $boards[(string) $linkedItem['id']] = (string) ($linkedItem['board']['id'] ?? '');
            }
            // links to other boards, or to items we can't see, aren't ours to remove
            $stay = array_filter($linked, fn (string $id) => $keepObjectIds === null
                || in_array($id, array_map('strval', $keepObjectIds), true)
                || ($boards[$id] ?? null) !== $toBoard);
            $properties[$columnId] = array_values(array_unique([...$stay, $toObjectId]));
        }
        return $this->patch($properties);
    }

    // --------------------------------------------------------------
    // --- private helpers (not part of interface) ------------------
    // --------------------------------------------------------------

    /**
     * Send the properties that differ from the loaded item
     *
     * @param array<string, mixed> $properties
     * @return self
     * @throws SyncModelToCrmException
     */
    private function patch(array $properties): self
    {
        $board = $this->boardId();
        $this->requireItem();

        $clear = (bool) config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.clear_null_values', false);
        $changed = [];
        $values = [];
        foreach ($properties as $property => $value) {
            if ($this->isEmpty($value)) {
                // a name can't be cleared
                if (!$clear || $property === self::NAME) {
                    continue;
                }
                $value = null;
            }
            if (!$this->isSame($property, $value, $this->crmObjectItem)) {
                $changed[$property] = $value;
                $values[$property] = $this->columnValue($property, $value);
            }
        }
        if (empty($changed)) {
            $this->logger->infoMid('The CRM record is already up to date.');
            return $this;
        }

        $this->request('update', self::MUTATION_UPDATE, [
            'board' => $board,
            'item' => $this->crmObjectItem['id'],
            'values' => json_encode($values),
        ]);
        $this->crmObjectItem = array_merge($this->crmObjectItem, $changed);
        foreach ($values as $property => $value) {
            $this->crmObjectItem[self::RAW][$property]['value'] = $value;
        }
        $this->logger->infoLow('Record updated. Properties: ' . implode(', ', array_keys($changed)));
        return $this;
    }

    /**
     * Convert an item to ['id' => '1', 'name' => 'Jane', 'email_1' => 'jane@example.com', ...]
     *
     * @param array $item
     * @return array
     * @throws CrmApiException
     */
    private function item(array $item): array
    {
        if (empty($item['id'])) {
            throw $this->unexpected();
        }
        $result = ['id' => (string) $item['id'], self::NAME => $item['name'] ?? null, self::RAW => []];
        foreach ($item['column_values'] ?? [] as $column) {
            // the raw value can be a json string
            $raw = is_string($column['value'] ?? null) ? json_decode($column['value'], true) : ($column['value'] ?? null);
            $result[self::RAW][$column['id']] = [
                'value' => $raw,
                'label' => $column['label'] ?? $column['url_text'] ?? null,
                'country' => $column['country_short_name'] ?? null,
            ];
            $result[$column['id']] = match ($column['type']) {
                'checkbox' => (bool) ($column['checked'] ?? false),
                'numbers' => $column['number'] ?? null,
                'email' => $column['email'] ?? null,
                'phone' => $column['phone'] ?? null,
                'link' => $column['url'] ?? null,
                'status' => $column['status'] ?? null,
                'dropdown' => array_column($column['values'] ?? [], 'label'),
                'board_relation' => array_map('strval', $column['linked_item_ids'] ?? []),
                // the text is in the timezone of the user, but the value is always UTC
                'date' => trim(($raw['date'] ?? '') . ' ' . ($raw['time'] ?? '')),
                default => $column['text'] ?? null,
            };
        }
        return $result;
    }

    /**
     * Is a local value the same as the one of the monday.com item?
     *
     * @param string $property
     * @param mixed $local
     * @param array $item
     * @param bool $ignoreCase
     * @return bool
     */
    private function isSame(string $property, mixed $local, array $item, bool $ignoreCase = false): bool
    {
        $remote = $item[$property] ?? null;
        $type = $this->column($property)['type'];

        // a structured value, so compare the keys that we send
        if (is_array($local) && !array_is_list($local)) {
            $raw = $item[self::RAW][$property]['value'] ?? null;
            return is_array($raw) && array_intersect_key($raw, $local) == $local;
        }
        if ($type === 'checkbox') {
            return (bool) $local === (bool) $remote;
        }
        if ($this->isEmpty($local) || $this->isEmpty($remote)) {
            return $this->isEmpty($local) && $this->isEmpty($remote);
        }
        if ($type === 'numbers') {
            return is_numeric($local) && is_numeric($remote) && (float) $local === (float) $remote;
        }
        if ($type === 'phone') {
            return $this->digits($local) === $this->digits($remote);
        }
        if (is_array($local) || is_array($remote)) {
            $local = array_map('strval', (array) $local);
            $remote = array_map('strval', (array) $remote);
            sort($local);
            sort($remote);
            return $local === $remote;
        }
        $local = trim((string) $local);
        $remote = trim((string) $remote);
        return $ignoreCase ? mb_strtolower($local) === mb_strtolower($remote) : $local === $remote;
    }

    /**
     * Convert a local value to a simple value that can be compared. An array with keys is meant
     * for monday.com as it is, e.g. ['phone' => '+12025550169', 'countryShortName' => 'US']
     *
     * @param string $property
     * @param mixed $value
     * @param bool $dateOnly
     * @return mixed
     * @throws SyncModelToCrmException
     */
    private function propertyValue(string $property, mixed $value, bool $dateOnly = false): mixed
    {
        $type = $this->column($property)['type'];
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
        if ($type === 'date' && !is_array($value)) {
            return $this->dateValue($value, $dateOnly);
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format($dateOnly ? 'Y-m-d' : DateTimeInterface::ATOM);
        }
        if (is_object($value)) {
            $value = $value instanceof Stringable ? (string) $value : json_decode(json_encode($value), true);
        }
        if (is_array($value) && !array_is_list($value)) {
            return $value;
        }
        if (in_array($type, ['dropdown', 'board_relation'], true)) {
            return array_map(fn ($item) => (string) ($item instanceof BackedEnum ? $item->value : $item), array_values((array) $value));
        }
        if (is_array($value)) {
            return json_encode($value);
        }
        return match ($type) {
            'checkbox' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'numbers' => is_numeric($value) ? (float) $value : (string) $value,
            default => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        };
    }

    /**
     * Convert a date to `Y-m-d` or, in UTC, `Y-m-d H:i:s`
     *
     * @param mixed $value
     * @param bool $dateOnly
     * @return string
     */
    private function dateValue(mixed $value, bool $dateOnly): string
    {
        if (!$value instanceof DateTimeInterface) {
            $dateOnly = $dateOnly || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value);
            try {
                $value = new DateTimeImmutable((string) $value);
            } catch (Exception) {
                // let monday.com reject it
                return (string) $value;
            }
        }
        return $dateOnly
            ? $value->format('Y-m-d')
            : DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Convert a value to what monday.com expects for the type of the column
     *
     * @param string $property
     * @param mixed $value
     * @return mixed
     */
    private function columnValue(string $property, mixed $value): mixed
    {
        // `null` clears any column
        if ($value === null || (is_array($value) && !array_is_list($value))) {
            return $value;
        }
        $raw = $this->crmObjectItem[self::RAW][$property] ?? [];
        // keep a display text that was entered in monday.com. By default it's the same as the value
        $label = $raw['label'] ?? null;
        $text = $this->isEmpty($label) || $label === ($this->crmObjectItem[$property] ?? null) ? $value : $label;

        return match ($this->column($property)['type']) {
            'checkbox' => $value ? ['checked' => 'true'] : null,
            'numbers' => is_float($value) ? json_encode($value) : $value,
            'email' => ['email' => $value, 'text' => $text],
            'link' => ['url' => $value, 'text' => $text],
            'phone' => ['phone' => $value] + (empty($raw['country']) ? [] : ['countryShortName' => $raw['country']]),
            'long_text' => ['text' => $value],
            'status' => ['label' => $value],
            'dropdown' => ['labels' => $value],
            'board_relation' => ['item_ids' => array_map('intval', $value)],
            'date' => array_combine(array_slice(['date', 'time'], 0, count($parts = explode(' ', $value, 2))), $parts),
            default => $value,
        };
    }

    /**
     * Get the search rule for a unique filter. Finds everything that contains the value.
     *
     * @param string $property
     * @param mixed $value
     * @return array{column_id: string, compare_value: mixed, operator: string}
     * @throws SyncModelToCrmException
     */
    private function searchRule(string $property, mixed $value): array
    {
        $type = $this->column($property)['type'];
        [$operator, $compare] = match (true) {
            // an email can have another display text, and only this operator searches in both
            is_string($value) && in_array($type, ['name', 'email'], true) => ['contains_text', [$value]],
            is_string($value) && in_array($type, ['text', 'long_text'], true) => ['contains_text', $value],
            is_string($value) && $type === 'phone' && $this->digits($value) !== '' => ['contains_text', $this->digits($value)],
            is_string($value) && $type === 'status' => ['contains_terms', $value],
            is_float($value) && $type === 'numbers' => ['any_of', [$value]],
            // one odd value should only fail its own sync, but retrying doesn't help
            in_array($type, ['name', 'email', 'text', 'long_text', 'phone', 'status', 'numbers'], true) =>
                throw new CrmApiException('monday.com can not search by the property `' . $property . '` (' . $type . ') with this value.', 400),
            default => throw new ConfigurationException('monday.com can not search by the property `' . $property . '` (' . $type . ').'),
        };
        return ['column_id' => $property, 'compare_value' => $compare, 'operator' => $operator];
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function digits(mixed $value): string
    {
        return (string) preg_replace('/\D+/', '', (string) $value);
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
     * Get the ids of all the columns we need to compare
     *
     * @param array<int, string> $extra
     * @return array<int, string>
     */
    private function columnIds(array $extra = []): array
    {
        $softDelete = $this->deleteRules['soft_delete'] ?? null;
        $ids = array_merge(
            array_keys($this->properties),
            array_keys($this->activeRules),
            array_keys(is_array($softDelete) ? $this->normalizeRules($softDelete) : []),
            $extra
        );
        return array_values(array_unique(array_map('strval', array_diff($ids, [self::NAME]))));
    }

    /**
     * Get a column of the board
     *
     * @param string $property
     * @return array{type: string, boards: array<int, string>, multiple: bool}
     * @throws SyncModelToCrmException
     */
    private function column(string $property): array
    {
        $this->columns ??= $this->describe();
        if (!isset($this->columns[$property])) {
            // it could be a new column
            $this->columns = $this->describe(true);
        }
        return $this->columns[$property] ?? throw new CrmApiException(
            'The monday.com board of the ' . $this->crmObjectType . ' has no column with the id `' . $property . '`.',
            400
        );
    }

    /**
     * Get the connect boards column that refers to the board of another object type
     *
     * @param string $toObjectType
     * @return string
     * @throws SyncModelToCrmException
     */
    private function linkColumn(string $toObjectType): string
    {
        $board = $this->boardId($toObjectType);
        $find = fn () => array_keys(array_filter(
            $this->columns,
            fn (array $column) => $column['type'] === 'board_relation' && in_array($board, $column['boards'], true)
        ));

        $this->columns ??= $this->describe();
        $ids = $find();
        if (empty($ids)) {
            // it could be a new column
            $this->columns = $this->describe(true);
            $ids = $find();
        }
        if (count($ids) !== 1) {
            throw new ConfigurationException(
                (empty($ids) ? 'No' : 'More than one') . ' monday.com connect boards column from ' . $this->crmObjectType . ' to ' . $toObjectType
                    . '. Set the `field` in the association rule, or define it on the other model.'
            );
        }
        return (string) $ids[0];
    }

    /**
     * Get the columns of the board, and cache them for a day
     *
     * @param bool $refresh
     * @return array<string, array{type: string, boards: array<int, string>, multiple: bool}>
     * @throws SyncModelToCrmException
     */
    private function describe(bool $refresh = false): array
    {
        $board = $this->boardId();
        $key = 'sync_modeltocrm:monday:' . hash('sha256', $this->host . '|' . ($this->envConf['access_token'] ?? '')) . ':columns:' . $board;
        $columns = $refresh ? null : Cache::get($key);
        if (is_array($columns)) {
            return $columns;
        }

        $result = $this->request('describe', self::QUERY_COLUMNS, ['board' => [$board]])['boards'][0] ?? throw new CrmApiException(
            'monday.com board ' . $board . ' does not exist, or the user of the token has no access to it.',
            404
        );
        $columns = [];
        foreach ($result['columns'] ?? [] as $column) {
            $settings = is_string($column['settings'] ?? null) ? json_decode($column['settings'], true) : ($column['settings'] ?? []);
            $columns[$column['id']] = [
                'type' => $column['type'],
                'boards' => array_map('strval', $settings['boardIds'] ?? []),
                'multiple' => (bool) ($settings['allowMultipleItems'] ?? true),
            ];
        }
        $columns[self::NAME] = ['type' => 'name', 'boards' => [], 'multiple' => false];
        Cache::put($key, $columns, 86400);
        return $columns;
    }

    /**
     * Get the board of an object type
     *
     * @param string|null $objectType Defaults to the type of the model
     * @return string
     * @throws SyncModelToCrmException
     */
    private function boardId(?string $objectType = null): string
    {
        $objectType ??= $this->crmObjectType;
        if (empty($objectType)) {
            throw new SyncModelToCrmException('monday.com object type not set. First set the object type using the `setup` method.');
        }
        if (ctype_digit($objectType)) {
            return $objectType;
        }
        $boards = $this->envConf['boards'] ?? [];
        $board = $boards[$objectType] ?? $boards[self::ALIASES[strtolower($objectType)] ?? strtolower($objectType)] ?? null;
        if (empty($board)) {
            throw new ConfigurationException('No monday.com board configured for the object type `' . $objectType . '`. Add its id to `boards` in the config.');
        }
        return (string) $board;
    }

    /**
     * @return CrmApiException
     */
    private function unexpected(): CrmApiException
    {
        return new CrmApiException('monday.com returned an unexpected result for the ' . $this->crmObjectType . '.');
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireProperties(): void
    {
        if (empty($this->properties)) {
            throw new SyncModelToCrmException('monday.com object properties not set. First set the properties using the `setup` method.');
        }
    }

    /**
     * @throws SyncModelToCrmException
     */
    private function requireItem(): void
    {
        if (!$this->crmObjectItemLoaded()) {
            throw new SyncModelToCrmException('monday.com object not loaded. First load the object using the `load` method.');
        }
    }

    // --------------------------------------------------------------
    // --- requests -------------------------------------------------
    // --------------------------------------------------------------

    /**
     * Send a GraphQL request
     *
     * @param string $action Used in the error message
     * @param string $query
     * @param array $variables
     * @param string|null $partial Accept errors if this result has an id, because the item exists then
     * @return array The data
     * @throws SyncModelToCrmException
     */
    private function request(string $action, string $query, array $variables, ?string $partial = null): array
    {
        if (!$this->connected()) {
            throw new SyncModelToCrmException('monday.com API not connected. Connect first using the `connect` method.');
        }
        $subject = $action . ' the ' . $this->crmObjectType;
        try {
            $response = $this->client->request('POST', $this->host . '/v2', [
                'headers' => [
                    'Authorization' => $this->envConf['access_token'],
                    'API-Version' => (string) (config('sync_modeltocrm.api.providers.' . self::PROVIDER . '.api_version') ?: '2026-10'),
                    'Accept' => 'application/json',
                    // monday.com runs a mutation with the same key only once, so every request can be retried
                    'Idempotency-Key' => (string) Str::uuid(),
                ],
                'json' => ['query' => $query, 'variables' => $variables],
            ]);
        } catch (GuzzleException $e) {
            throw $this->noResponse('monday.com could not ' . $subject . '.', $e);
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $json = json_decode($body, true);
        $data = is_array($json['data'] ?? null) ? $json['data'] : null;
        if ($status === 200 && $data !== null && empty($json['errors'])) {
            return $data;
        }

        $exception = $this->apiException($subject, $status, $body);
        if ($status === 200 && $partial !== null && !empty($data[$partial]['id'])) {
            $this->logger->errorHigh('Only partly successful: ' . $exception->getMessage());
            return $data;
        }
        throw $exception;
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
        $json = json_decode($body, true);
        $errors = array_filter(is_array($json['errors'] ?? null) ? $json['errors'] : [], 'is_array');
        $this->logger->errorLow('monday.com response: ' . ($errors[0]['message'] ?? 'none'));

        // codes only, never free text
        $codes = array_values(array_unique(array_filter(
            array_map(fn (array $error) => $error['extensions']['code'] ?? null, $errors),
            fn ($code) => is_string($code) && preg_match('/^\w+$/', $code)
        )));

        // most errors have status 200, with the real one in the body
        if ($status === 200) {
            $status = (int) ($errors[0]['extensions']['status_code'] ?? 0);
            $status = $status >= 400 ? $status : 400;
        }

        return new CrmApiException(
            'monday.com could not ' . $subject . '. Status: ' . $status . ($codes ? ', code: ' . implode(', ', $codes) : '') . '.',
            $status,
            $body,
            null,
            array_intersect($codes, self::TEMPORARY_ERRORS) ? true : null
        );
    }
}
