<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Wazza\SyncModelToCrm\Exceptions\ConfigurationException;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;
use Wazza\SyncModelToCrm\Tests\Fixtures\Entity;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeMondayController;
use Wazza\SyncModelToCrm\Tests\Fixtures\User;

class Boat extends Model
{
    protected $guarded = [];
    protected $casts = ['day' => 'date'];
    public $syncModelCrmRelatedObject = '11';
}

function mData(array $data): Response
{
    return json(['data' => $data, 'extensions' => ['request_id' => 'x']]);
}

function mColumn(string $id, string $type, array $settings = []): array
{
    return ['id' => $id, 'type' => $type, 'settings' => $settings];
}

function mBoard(array ...$extra): Response
{
    return mData(['boards' => [['id' => '11', 'columns' => [
        mColumn('name', 'name'), mColumn('email', 'email'), mColumn('stage', 'status'), mColumn('phone', 'phone'),
        mColumn('accounts', 'board_relation', ['boardIds' => [22], 'allowMultipleItems' => true]), ...$extra,
    ]]]]);
}

function mEmail(?string $email, ?string $label = null): array
{
    return ['id' => 'email', 'type' => 'email', 'text' => '', 'value' => null, 'email' => $email, 'label' => $label ?? $email];
}

function mStage(?string $label): array
{
    return ['id' => 'stage', 'type' => 'status', 'text' => $label, 'value' => '{"index":1}', 'status' => $label];
}

function mItem(string $id, array $values = [], string $name = 'Jane', string $board = '11', string $state = 'active'): array
{
    return ['id' => $id, 'name' => $name, 'state' => $state, 'board' => ['id' => $board], 'column_values' => $values ?: [mEmail('jane@example.com'), mStage(null)]];
}

function mItems(array ...$items): Response
{
    return mData(['items' => $items]);
}

function mFound(array $items = [], ?string $cursor = null): Response
{
    return mData(['boards' => [['items_page' => ['cursor' => $cursor, 'items' => $items]]]]);
}

function mLinks(array $linked): Response
{
    return mData(['items' => [['id' => '100', 'column_values' => [[
        'id' => 'accounts',
        'linked_item_ids' => array_map('strval', array_keys($linked)),
        'linked_items' => array_map(fn ($id) => ['id' => (string) $id, 'board' => ['id' => $linked[$id]]], array_keys(array_filter($linked))),
    ]]]]]);
}

function mDone(string $mutation = 'change_multiple_column_values', string $id = '100'): Response
{
    return mData([$mutation => ['id' => $id]]);
}

function mError(string $code, int $status = 200, array $extensions = [], ?array $data = null): Response
{
    return json(['data' => $data, 'errors' => [['message' => 'Something went wrong', 'extensions' => ['code' => $code] + $extensions]]], $status);
}

function monday(Model $model, array $mapping): FakeMondayController
{
    return (new FakeMondayController())->connect('sandbox')->setup($model, $mapping);
}

function mCrmId(Model $model): ?string
{
    return SmtcExternalKeyLookup::object($model->getTable(), (string) $model->getKey())->where('ext_provider', 'monday')->value('ext_object_id');
}

function mapToMonday(Model $model, string $id, string $type): void
{
    SmtcExternalKeyLookup::updateKeyLookup((string) $model->getKey(), $model->getTable(), 'monday', 'sandbox', $type, $id);
}

/** What was requested, e.g. ['boards', 'items', 'change_multiple_column_values'] */
function mSent(): array
{
    return array_map(function (int $index) {
        preg_match('/\{\s*(\w+)[^{]*\{\s*(items_page)?/', substr(sentBody($index)['query'], strpos(sentBody($index)['query'], ')')), $match);
        return $match[2] ?? $match[1];
    }, array_keys(FakeHubSpotController::$history));
}

function mVariables(int $index): array
{
    return sentBody($index)['variables'];
}

/** The column values of a mutation */
function mValues(int $index): array
{
    return json_decode(mVariables($index)['values'], true);
}

beforeEach(function () {
    $this->user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->user->syncModelCrmPropertyMapping = ['monday' => ['name' => 'name', 'email' => 'email']];
    $this->user->syncModelCrmUniqueSearch = ['monday' => ['email' => 'email']];
    $this->user->syncModelCrmActiveRules = ['monday' => ['stage' => 'Active']];
    $this->user->syncModelCrmDeleteRules = ['soft_delete' => ['monday' => ['stage' => 'Deleted']], 'hard_delete' => ['monday' => true]];
    $this->user->syncModelCrmAssociateRules = [['assocMethod' => 'entity', 'provider' => ['monday' => true]]];
});

afterEach(fn () => expect(FakeHubSpotController::$mock->count())->toBe(0));

describe('create and update', function () {
    it('creates an item with the active rules', function () {
        hubspot(mBoard(), mFound(), mDone('create_item'));
        $this->user->syncToCrm();

        expect(mSent())->toBe(['boards', 'items_page', 'create_item']);
        expect(sent()[0])->toBe('POST /v2');
        expect(sentRequest(0)->getUri()->getHost())->toBe('api.monday.com');
        expect(sentRequest(0)->getHeaderLine('Authorization'))->toBe('monday-token');
        expect(sentRequest(0)->getHeaderLine('API-Version'))->toBe('2026-10');
        expect(mVariables(1))->toBe([
            'board' => ['11'], 'columns' => ['email', 'stage'],
            'rules' => [['column_id' => 'email', 'compare_value' => ['jane@example.com'], 'operator' => 'contains_text']],
            'limit' => 100,
        ]);
        expect(mVariables(2)['board'])->toBe('11')->and(mVariables(2)['name'])->toBe('Jane');
        expect(mValues(2))->toBe(['email' => ['email' => 'jane@example.com', 'text' => 'jane@example.com'], 'stage' => ['label' => 'Active']]);
        expect(mCrmId($this->user))->toBe('100');
    });

    it('updates only what changed, and caches the columns', function () {
        mapToMonday($this->user, '100', 'contact');
        hubspot(mBoard(), mItems(mItem('100', [], 'Old')), mDone());
        $this->user->syncToCrm();
        expect(mSent())->toBe(['boards', 'items', 'change_multiple_column_values']);
        expect(mVariables(2)['item'])->toBe('100');
        expect(mValues(2))->toBe(['name' => 'Jane']);

        hubspot(mItems(mItem('100')));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(4);
    });

    it('searches again when the mapped item is gone', function (?array $item) {
        mapToMonday($this->user, '100', 'contact');
        hubspot(mBoard(), $item ? mItems($item) : mItems(), mFound([mItem('200')]));
        $this->user->syncToCrm();
        expect(mCrmId($this->user))->toBe('200');
    })->with([
        'missing' => [null],
        'archived' => [mItem('100', [], 'Jane', '11', 'archived')],
        'deleted' => [mItem('100', [], 'Jane', '11', 'deleted')],
    ]);

    it('does not create an item again when it was moved to another board', function () {
        mapToMonday($this->user, '100', 'contact');
        hubspot(mBoard(), mItems(mItem('100', [], 'Jane', '77')));
        $this->user->syncToCrm();
        expect(mSent())->toBe(['boards', 'items']);
    });

    it('needs a name', function () {
        hubspot(mBoard());
        expect(fn () => monday(new Boat(['x' => 'a@b.c']), ['x' => 'email'])->create())->toThrow(ConfigurationException::class, 'needs a name');
        expect(fn () => monday(new Boat(['x' => null]), ['x' => 'name'])->create())->toThrow(CrmApiException::class, 'name is empty');
    });

    it('keeps the id of an item that was created with errors', function () {
        hubspot(mBoard(), mFound(), mError('ColumnValueException', 200, [], ['create_item' => ['id' => '100']]));
        $this->user->syncToCrm();
        expect(mCrmId($this->user))->toBe('100');
    });
});

describe('searching', function () {
    it('uses the right rule for every type', function (string $type, mixed $value, string $operator, mixed $compare) {
        hubspot(mBoard(mColumn('f', $type)), mFound());
        monday(new Boat(['name' => 'x']), ['name' => 'name'])->load(null, ['f' => $value]);
        expect(mVariables(1)['rules'])->toBe([['column_id' => 'f', 'compare_value' => $compare, 'operator' => $operator]]);
    })->with([
        ['text', 'a"b', 'contains_text', 'a"b'],
        ['phone', '+1 (202) 555-0169', 'contains_text', '12025550169'],
        ['numbers', '5.5', 'any_of', [5.5]],
        ['status', 'Done', 'contains_terms', 'Done'],
    ]);

    it('only accepts an item that really matches', function () {
        hubspot(mBoard(), mFound([
            mItem('9', [mEmail('mary.jane@example.com')]),
            mItem('101', [mEmail('jane@example.com')]),
            // found by its address, although it has another display text
            mItem('20', [mEmail('Jane@Example.com', 'Work email')]),
        ]));
        $crm = monday($this->user, ['name' => 'name'])->load(null, ['email' => 'jane@example.com']);
        expect(array_column($crm->getCrmObjectResults(), 'id'))->toBe(['20', '101']);
        expect($crm->getCrmObjectItem()['id'])->toBe('20');
    });

    it('does not create an item when there were too many to compare', function () {
        hubspot(mBoard(), mFound([mItem('9', [mEmail('mary.jane@example.com')])], 'next'));
        monday($this->user, ['name' => 'name'])->load(null, ['email' => 'jane@example.com']);
    })->throws(CrmApiException::class, 'Too many similar');

    it('refuses values that can not be searched', function (string $type, mixed $value) {
        hubspot(mBoard(mColumn('f', $type)));
        monday(new Boat(['name' => 'x']), ['name' => 'name'])->load(null, ['f' => $value]);
    })->with([['checkbox', true], ['date', '2026-03-04'], ['dropdown', 'a']])->throws(ConfigurationException::class);

    it('only fails the sync itself when a value can not be searched', function (string $type, string $value) {
        hubspot(mBoard(mColumn('f', $type)));
        try {
            monday(new Boat(['name' => 'x']), ['name' => 'name'])->load(null, ['f' => $value]);
            $this->fail('Nothing was thrown.');
        } catch (CrmApiException $e) {
            expect($e->isRetryable())->toBeFalse();
            expect($e->getMessage())->not->toContain($value);
        }
    })->with([['numbers', 'abc'], ['phone', 'unknown']]);

    it('never searches with an empty value', function () {
        hubspot(mBoard());
        $crm = monday(new Boat(['name' => 'x']), ['name' => 'name']);
        expect($crm->load(null, ['name' => 'x', 'email' => ''])->crmObjectItemLoaded())->toBeFalse();
        expect($crm->load()->crmObjectItemLoaded())->toBeFalse();
    });

    it('looks again for a new column, and rejects an unknown one', function () {
        hubspot(mBoard(), mBoard(mColumn('new', 'text')));
        monday(new Boat(['name' => 'x']), ['name' => 'new']);

        hubspot(mBoard());
        expect(fn () => monday(new Boat(['name' => 'x']), ['name' => 'nope']))->toThrow(CrmApiException::class, 'has no column');
    });
});

describe('delete and restore', function () {
    beforeEach(fn () => mapToMonday($this->user, '100', 'contact'));

    it('applies the soft delete and active rules', function () {
        $this->user->delete();
        hubspot(mBoard(), mItems(mItem('100', [mEmail('jane@example.com'), mStage('Active')])), mDone());
        $this->user->syncToCrmDelete();
        expect(mValues(2))->toBe(['stage' => ['label' => 'Deleted']]);

        $this->user->restore();
        hubspot(mItems(mItem('100', [mEmail('jane@example.com'), mStage('Deleted')])), mDone());
        $this->user->syncToCrmRestore(false);
        expect(mValues(4))->toBe(['stage' => ['label' => 'Active']]);
    });

    it('deletes the item of a hard deleted model, if the rule is on', function (bool $rule) {
        $this->user->syncModelCrmDeleteRules = ['hard_delete' => ['monday' => $rule]];
        $this->user->forceDelete();
        hubspot(mBoard(), mItems(mItem('100')), ...($rule ? [mDone('delete_item')] : []));
        $this->user->syncToCrmDelete();
        expect(mSent())->toBe($rule ? ['boards', 'items', 'delete_item'] : ['boards', 'items']);
        expect(mCrmId($this->user))->toBe($rule ? null : '100');
    })->with([true, false]);
});

describe('associations', function () {
    beforeEach(function () {
        $entity = Entity::create(['name' => 'Acme']);
        $this->user->update(['entity_id' => $entity->id]);
        mapToMonday($this->user, '100', 'contact');
        // `company` is an alias of `account`
        mapToMonday($entity, '900', 'company');
    });

    it('replaces the linked account, but keeps links that are not ours', function () {
        // 800 is another account, 700 is on another board, and 600 is hidden from us
        hubspot(mBoard(), mItems(mItem('100')), mLinks([800 => '22', 700 => '55', 600 => null]), mDone());
        $this->user->syncToCrm();
        expect(mValues(3))->toBe(['accounts' => ['item_ids' => [700, 600, 900]]]);
    });

    it('leaves an existing link alone', function () {
        hubspot(mBoard(), mItems(mItem('100')), mLinks([900 => '22']));
        $this->user->syncToCrm();
        expect(mSent())->toBe(['boards', 'items', 'items']);
    });

    it('keeps the targets of other rules, and everything when they are not all known', function (?array $keep, array $expected) {
        hubspot(mBoard(), mItems(mItem('100')), mLinks([800 => '22', 801 => '22']), mDone());
        monday($this->user, ['name' => 'name'])->load('100')->associate('account', '900', [], $keep);
        expect(mValues(3)['accounts']['item_ids'])->toBe($expected);
    })->with([[['801', '900'], [801, 900]], [null, [800, 801, 900]]]);

    it('replaces the link of a column that allows one item', function () {
        hubspot(mBoard(mColumn('one', 'board_relation', ['boardIds' => [22], 'allowMultipleItems' => false])), mItems(mItem('100')), mLinks([]), mDone());
        monday($this->user, ['name' => 'name'])->load('100')->associate('account', '900', [['field' => 'one']], null);
        expect(mValues(3))->toBe(['one' => ['item_ids' => [900]]]);
    });

    it('needs a column when there is no single match', function () {
        hubspot(mBoard(mColumn('more', 'board_relation', ['boardIds' => [22]])), mItems(mItem('100')));
        $crm = monday($this->user, ['name' => 'name'])->load('100');
        expect(fn () => $crm->associate('account', '900'))->toThrow(ConfigurationException::class, 'More than one');
        expect(fn () => $crm->associate('account', '900', [['field' => 'email']]))->toThrow(ConfigurationException::class, 'not a connect boards column');
        hubspot(mBoard());
        expect(fn () => $crm->associate('deal', '900'))->toThrow(ConfigurationException::class, 'No monday.com connect');
    });
});

describe('values', function () {
    it('converts to the type of the column', function (string $type, mixed $local, mixed $expected) {
        hubspot(mBoard(mColumn('f', $type)), mDone('create_item'));
        monday(new Boat(['name' => 'x', 'f' => $local]), ['name' => 'name', 'f' => 'f'])->create();
        expect(mValues(1))->toBe(['f' => $expected]);
    })->with([
        ['text', 5, '5'],
        ['long_text', 'abc', ['text' => 'abc']],
        ['numbers', '12.50', '12.5'],
        ['numbers', 100, '100'],
        ['checkbox', 1, ['checked' => 'true']],
        ['checkbox', false, null],
        ['link', 'https://a.b', ['url' => 'https://a.b', 'text' => 'https://a.b']],
        ['phone', '+12025550169', ['phone' => '+12025550169']],
        ['phone', ['phone' => '+12025550169', 'countryShortName' => 'US'], ['phone' => '+12025550169', 'countryShortName' => 'US']],
        ['date', '2026-03-04', ['date' => '2026-03-04']],
        ['date', new DateTimeImmutable('2026-03-04T01:00:00+02:00'), ['date' => '2026-03-03', 'time' => '23:00:00']],
        ['dropdown', ['a', 'b'], ['labels' => ['a', 'b']]],
        ['people', ['personsAndTeams' => [['id' => 1, 'kind' => 'person']]], ['personsAndTeams' => [['id' => 1, 'kind' => 'person']]]],
    ]);

    it('sends a date cast without a time', function () {
        hubspot(mBoard(mColumn('f', 'date')), mDone('create_item'));
        monday(new Boat(['name' => 'x', 'day' => '2026-03-04']), ['name' => 'name', 'day' => 'f'])->create();
        expect(mValues(1))->toBe(['f' => ['date' => '2026-03-04']]);
    });

    it('sees equal values as equal', function (string $type, mixed $local, array $remote) {
        hubspot(mBoard(mColumn('f', $type)), mItems(mItem('1', [['id' => 'f', 'type' => $type] + $remote])));
        monday(new Boat(['x' => $local]), ['x' => 'f'])->load('1')->update();
        expect(sent())->toHaveCount(2);
    })->with([
        ['numbers', '12.50', ['number' => 12.5]],
        ['checkbox', false, ['checked' => null]],
        ['date', new DateTimeImmutable('2026-03-04T05:06:07Z'), ['value' => '{"date":"2026-03-04","time":"05:06:07","icon":null}']],
        ['date', '2026-03-04', ['value' => ['date' => '2026-03-04', 'time' => null]]],
        ['dropdown', ['b', 'a'], ['values' => [['label' => 'a'], ['label' => 'b']]]],
        ['phone', '+1 202 555 0169', ['phone' => '12025550169']],
        ['text', 'Jane ', ['text' => 'Jane']],
        ['people', ['personsAndTeams' => [['id' => 1, 'kind' => 'person']]], ['value' => '{"changed_at":"x","personsAndTeams":[{"id":1,"kind":"person"}]}']],
    ]);

    it('keeps a display text and country that were entered in monday.com', function () {
        $phone = ['id' => 'phone', 'type' => 'phone', 'phone' => '+12025550000', 'country_short_name' => 'US'];
        hubspot(mBoard(), mItems(mItem('1', [mEmail('old@example.com', 'Work email'), $phone])), mDone());
        monday(new Boat(['a' => 'new@example.com', 'b' => '+12025550169']), ['a' => 'email', 'b' => 'phone'])->load('1')->update();
        expect(mValues(2))->toBe([
            'email' => ['email' => 'new@example.com', 'text' => 'Work email'],
            'phone' => ['phone' => '+12025550169', 'countryShortName' => 'US'],
        ]);
    });

    it('leaves empty values alone, unless configured to clear them', function () {
        hubspot(mBoard(), mItems(mItem('1')));
        $crm = monday(new Boat(['a' => null, 'b' => null]), ['a' => 'email', 'b' => 'name'])->load('1')->update();
        expect(sent())->toHaveCount(2);

        config(['sync_modeltocrm.api.providers.monday.clear_null_values' => true]);
        hubspot(mDone());
        $crm->update();
        // a name can't be cleared
        expect(mValues(2))->toBe(['email' => null]);
    });
});

describe('failures', function () {
    it('never creates an item when loading failed', function ($response) {
        mapToMonday($this->user, '100', 'contact');
        config(['sync_modeltocrm.http.max_retries' => 0, 'sync_modeltocrm.throw_exceptions' => true]);
        hubspot(mBoard());
        FakeHubSpotController::$mock->append($response);
        expect(fn () => $this->user->syncToCrm())->toThrow(CrmApiException::class);
        expect(mSent())->toBe(['boards', 'items']);
    })->with([
        fn () => mError('InternalServerError'),
        fn () => mError('UserUnauthorizedException', 200, ['status_code' => 403], ['items' => []]),
        fn () => mError('COMPLEXITY_BUDGET_EXHAUSTED', 429),
        fn () => mData([]),
        fn () => json(['data' => null]),
        fn () => new Response(200, [], '<html>'),
        fn () => new Response(302, ['Location' => 'https://elsewhere.test']),
        fn () => new ConnectException('Timeout', new Request('POST', 'x')),
    ]);

    it('never creates an item when the search failed', function (Response $response) {
        config(['sync_modeltocrm.throw_exceptions' => true]);
        hubspot(mBoard(), $response);
        expect(fn () => $this->user->syncToCrm())->toThrow(CrmApiException::class);
        expect(mSent())->toBe(['boards', 'items_page']);
    })->with([fn () => mData(['boards' => []]), fn () => mError('InvalidArgumentException')]);

    it('safely retries every request with the same idempotency key', function (int $status) {
        hubspot(mBoard(), mFound(), mError('X', $status), mDone('create_item'));
        $this->user->syncToCrm();
        expect(mCrmId($this->user))->toBe('100');

        $keys = array_map(fn (int $index) => sentRequest($index)->getHeaderLine('Idempotency-Key'), [0, 1, 2]);
        expect(array_unique(array_filter($keys)))->toHaveCount(3);
    })->with([409, 423, 429, 500, 503]);

    it('knows which errors are temporary', function (Response $response, int $status, bool $retryable) {
        hubspot($response);
        try {
            monday($this->user, ['name' => 'name']);
        } catch (CrmApiException $e) {
            expect($e->getMessage())->toBe('monday.com could not describe the contact. Status: ' . $status . ', code: X_CODE.');
            expect($e->isRetryable())->toBe($retryable);
        }
        expect(isset($e))->toBeTrue();
    })->with([
        [fn () => mError('X_CODE'), 400, false],
        [fn () => mError('X_CODE', 401), 401, false],
        [fn () => mError('X_CODE', 200, ['status_code' => 403]), 403, false],
        [fn () => mError('X_CODE', 200, ['status_code' => 500]), 500, true],
    ]);

    it('retries later when the API is blocked', function () {
        hubspot(mError('API_TEMPORARILY_BLOCKED'));
        try {
            monday($this->user, ['name' => 'name']);
        } catch (CrmApiException $e) {
            expect($e->isRetryable())->toBeTrue();
        }
        expect(isset($e))->toBeTrue();
    });

    it('reports a board that does not exist', function () {
        hubspot(mData(['boards' => []]));
        monday($this->user, ['name' => 'name']);
    })->throws(CrmApiException::class, 'board 11 does not exist');

    it('reports missing configuration', function () {
        config(['sync_modeltocrm.api.providers.monday.sandbox.boards' => []]);
        expect(fn () => monday($this->user, ['name' => 'name']))->toThrow(ConfigurationException::class, 'No monday.com board configured');
        config(['sync_modeltocrm.api.providers.monday.sandbox.access_token' => null]);
        expect(fn () => (new FakeMondayController())->connect('sandbox'))->toThrow(CrmApiException::class);
        expect(fn () => (new FakeMondayController())->connect('nope'))->toThrow(ConfigurationException::class);
        expect(fn () => (new FakeMondayController())->load('1'))->toThrow(SyncModelToCrmException::class);
    });

    it('never logs property values or the token', function () {
        config(['sync_modeltocrm.logging.level' => 3]);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        hubspot(mBoard(), mFound(), mDone('create_item'), mItems(mItem('100', [], 'Old')), mError('ColumnValueException'));
        $this->user->syncToCrm();
        $this->user->syncToCrm();
        expect(implode("\n", $logged))->toContain('ColumnValueException')
            ->not->toContain('jane@example.com')->not->toContain('Jane')->not->toContain('monday-token');
    });
});
