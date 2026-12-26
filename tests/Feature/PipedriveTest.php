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
use Wazza\SyncModelToCrm\Tests\Fixtures\FakePipedriveController;
use Wazza\SyncModelToCrm\Tests\Fixtures\User;

const PD = '/api/v2/';
const HASH = 'dcf558aac1ae4e8c4f849ba5e668430d8df9be12';

class Quote extends Model
{
    protected $guarded = [];
    public $syncModelCrmRelatedObject = 'deal';
}

/** One Pipedrive record, or a list of them */
function pd(array $data, int $status = 200): Response
{
    return json(['success' => true, 'data' => $data], $status);
}

function pdFound(array $ids = [], ?string $cursor = null): Response
{
    return json([
        'success' => true,
        'data' => ['items' => array_map(fn ($id) => ['result_score' => 1, 'item' => ['id' => $id]], $ids)],
        'additional_data' => ['next_cursor' => $cursor],
    ]);
}

function person(int $id, array $data = []): array
{
    return $data + ['id' => $id, 'name' => 'Jane', 'emails' => emails('jane@example.com'), 'phones' => [], 'org_id' => null, 'is_deleted' => false, 'custom_fields' => []];
}

/** The first email is the primary one */
function emails(string ...$emails): array
{
    return array_map(fn ($email, $i) => ['value' => $email, 'label' => $i ? 'home' : 'work', 'primary' => $i === 0], $emails, array_keys($emails));
}

function pdError(int $status, string $error = 'Something went wrong'): Response
{
    return json(['success' => false, 'error' => $error], $status);
}

function pipedrive(Model $model, array $mapping): FakePipedriveController
{
    return (new FakePipedriveController())->connect('sandbox')->setup($model, $mapping);
}

function pdCrmId(Model $model): ?string
{
    return SmtcExternalKeyLookup::object($model->getTable(), (string) $model->getKey())->where('ext_provider', 'pipedrive')->value('ext_object_id');
}

function mapToPipedrive(Model $model, string $id, string $type): void
{
    SmtcExternalKeyLookup::updateKeyLookup((string) $model->getKey(), $model->getTable(), 'pipedrive', 'sandbox', $type, $id);
}

beforeEach(function () {
    $this->user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->user->syncModelCrmPropertyMapping = ['pipedrive' => ['name' => 'name', 'email' => 'email']];
    $this->user->syncModelCrmUniqueSearch = ['pipedrive' => ['email' => 'email']];
    $this->user->syncModelCrmActiveRules = ['pipedrive' => ['label_ids' => [1]]];
    $this->user->syncModelCrmDeleteRules = ['soft_delete' => ['pipedrive' => ['label_ids' => [2]]], 'hard_delete' => ['pipedrive' => true]];
    $this->user->syncModelCrmRelatedObject = 'person';
    $this->user->syncModelCrmAssociateRules = [['assocMethod' => 'entity', 'provider' => ['pipedrive' => true]]];
});

afterEach(fn () => expect(FakeHubSpotController::$mock->count())->toBe(0));

describe('create and update', function () {
    it('creates a person with the active rules', function () {
        hubspot(pdFound(), pd(person(5), 201));
        $this->user->syncToCrm();

        expect(sent())->toBe(['GET ' . PD . 'persons/search', 'POST ' . PD . 'persons']);
        parse_str(sentRequest(0)->getUri()->getQuery(), $query);
        expect($query)->toEqual(['term' => 'jane@example.com', 'fields' => 'email', 'exact_match' => 'true', 'limit' => '100']);
        expect(sentBody(1))->toBe(['name' => 'Jane', 'emails' => [['value' => 'jane@example.com', 'label' => 'work', 'primary' => true]], 'label_ids' => [1]]);
        expect(sentRequest(1)->getHeaderLine('x-api-token'))->toBe('pipedrive-token');
        expect(sentRequest(1)->getUri()->getHost())->toBe('api.pipedrive.com');
        expect(pdCrmId($this->user))->toBe('5');
    });

    it('updates only what changed, and keeps the other emails', function () {
        mapToPipedrive($this->user, '5', 'person');
        hubspot(pd(person(5, ['emails' => emails('old@example.com', 'private@example.com')])), pd(person(5)));
        $this->user->syncToCrm();

        expect(sent()[1])->toBe('PATCH ' . PD . 'persons/5');
        expect(sentBody(1))->toBe(['emails' => [
            ['value' => 'jane@example.com', 'label' => 'work', 'primary' => true],
            ['value' => 'private@example.com', 'label' => 'home', 'primary' => false],
        ]]);
    });

    it('keeps the primary email of a person that was found by a secondary one', function () {
        $person = person(5, ['emails' => emails('work@example.com', 'JANE@example.com', 'other@example.com')]);
        hubspot(pdFound([5]), pd([$person]), pd($person));
        $this->user->syncToCrm();
        expect(sentBody(2)['emails'])->toBe([
            ['value' => 'jane@example.com', 'label' => 'home', 'primary' => true],
            ['value' => 'work@example.com', 'label' => 'work', 'primary' => false],
            ['value' => 'other@example.com', 'label' => 'home', 'primary' => false],
        ]);
    });

    it('finds a person by a date', function () {
        $user = User::find($this->user->id)->mergeCasts(['email' => 'date']);
        $user->email = '1990-05-01';
        $user->syncModelCrmPropertyMapping = ['pipedrive' => ['name' => 'name', 'email' => HASH]];
        $user->syncModelCrmUniqueSearch = ['pipedrive' => ['email' => HASH]];
        $user->syncModelCrmRelatedObject = 'person';
        $user->syncModelCrmActiveRules = [];
        hubspot(pdFound([5]), pd([person(5, ['custom_fields' => [HASH => '1990-05-01']])]));
        $user->syncToCrm();
        expect(pdCrmId($user))->toBe('5');
    });

    it('never has the search term in an exception', function () {
        FakeHubSpotController::$mock->append(new ConnectException('cURL error 28: Timeout for https://x.test/?term=jane@example.com', new Request('GET', 'x')));
        try {
            app(Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController::class)->setModel($this->user)->throwOnFailure()->execute();
            $this->fail('Nothing was thrown.');
        } catch (CrmApiException $e) {
            expect((string) $e)->toContain('no response (cURL error 28).')->not->toContain('?term=');
            expect($e->isRetryable())->toBeTrue();
        }
    });

    it('sends nothing when nothing changed', function () {
        mapToPipedrive($this->user, '5', 'person');
        hubspot(pd(person(5)));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(1);
    });

    it('searches again when the mapped record is gone', function (Response $response) {
        mapToPipedrive($this->user, '5', 'person');
        hubspot($response, pdFound(), pd(person(6), 201));
        $this->user->syncToCrm();
        expect(pdCrmId($this->user))->toBe('6');
    })->with([
        'permanently deleted' => fn () => pdError(404),
        'recently deleted' => fn () => pd(person(5, ['is_deleted' => true])),
    ]);

    it('fills in the missing half of a new name', function () {
        hubspot(pd(person(5), 201));
        pipedrive($this->user, ['name' => 'first_name'])->create();
        expect(sentBody(0))->toEqual(['first_name' => 'Jane', 'last_name' => '', 'label_ids' => [1]]);
    });
});

describe('finding a record', function () {
    it('checks the complete records before using one', function () {
        hubspot(
            pdFound([7, 8, 9]),
            pd([person(9), person(8, ['is_deleted' => true]), person(7, ['emails' => emails('jane@example.com.au')])]),
        );
        $this->user->syncToCrm();
        expect(sentRequest(1)->getUri()->getQuery())->toBe('ids=7%2C8%2C9&limit=100');
        expect(pdCrmId($this->user))->toBe('9');
    });

    it('requires all filters to match, over all pages', function () {
        $this->user->syncModelCrmUniqueSearch = ['pipedrive' => ['name' => 'name', 'email' => 'email']];
        hubspot(
            pdFound([7], 'next'), pd([person(7, ['emails' => emails('other@example.com')])]),
            pdFound([8]), pd([person(8, ['name' => 'JANE'])]), pd(person(8)),
        );
        $this->user->syncToCrm();
        expect(sentRequest(2)->getUri()->getQuery())->toContain('cursor=next');
        expect(pdCrmId($this->user))->toBe('8');
    });

    it('finds phones in any format and custom fields by their own value', function () {
        $quote = new Quote(['name' => 'x']);
        $quote->syncModelCrmRelatedObject = 'person';
        $crm = pipedrive($quote, ['name' => 'name']);

        hubspot(pdFound([1]), pd([person(1, ['phones' => [['value' => '+372 555-55', 'primary' => true]]])]));
        expect($crm->load(null, ['phone' => '+37255555'])->getCrmObjectItem()['id'])->toBe(1);

        hubspot(pdFound([1, 2]), pd([person(1, ['custom_fields' => [strrev(HASH) => 'A1']]), person(2, ['custom_fields' => [HASH => 'a1']])]));
        expect($crm->load(null, [HASH => 'A1'])->getCrmObjectItem()['id'])->toBe(2);
        expect($crm->getCrmObjectTotal())->toBe(1);
        expect(sentRequest(2)->getUri()->getQuery())->toContain('fields=custom_fields');
    });

    it('never searches with an empty value, or a property that can not be searched', function () {
        $crm = pipedrive($this->user, ['name' => 'name']);
        expect($crm->load(null, ['email' => ''])->crmObjectItemLoaded())->toBeFalse();
        expect($crm->load(null, [])->crmObjectItemLoaded())->toBeFalse();
        expect(sent())->toBe([]);
        expect(fn () => $crm->load(null, ['owner_id' => 3]))->toThrow(ConfigurationException::class);
    });
});

describe('delete and restore', function () {
    beforeEach(fn () => mapToPipedrive($this->user, '5', 'person'));

    it('applies the soft delete and active rules', function () {
        $this->user->delete();
        hubspot(pd(person(5, ['label_ids' => [1]])), pd(person(5)));
        $this->user->syncToCrmDelete();
        expect(sentBody(1))->toBe(['label_ids' => [2]]);

        $this->user->restore();
        hubspot(pd(person(5, ['label_ids' => [2]])), pd(person(5)));
        $this->user->syncToCrmRestore(false);
        expect(sentBody(3))->toBe(['label_ids' => [1]]);
    });

    it('deletes the record of a hard deleted model', function () {
        $this->user->forceDelete();
        hubspot(pd(person(5)), pd(['id' => 5]));
        $this->user->syncToCrmDelete();
        expect(sent()[1])->toBe('DELETE ' . PD . 'persons/5');
        expect(pdCrmId($this->user))->toBeNull();
    });

    it('does not delete when the rule is off', function () {
        $this->user->syncModelCrmDeleteRules = [];
        $this->user->forceDelete();
        hubspot(pd(person(5)));
        $this->user->syncToCrmDelete();
        expect(sent())->toHaveCount(1);
    });
});

describe('associations', function () {
    beforeEach(function () {
        $entity = Entity::create(['name' => 'Acme']);
        $this->user->update(['entity_id' => $entity->id]);
        mapToPipedrive($this->user, '5', 'person');
        // `company` is an alias of `organization`
        mapToPipedrive($entity, '20', 'company');
    });

    it('links a person to its organization', function (mixed $spec, array $expected) {
        $this->user->syncModelCrmAssociateRules = [['assocMethod' => 'entity', 'provider' => ['pipedrive' => $spec]]];
        hubspot(pd(person(5)), pd(person(5)));
        $this->user->syncToCrm();
        expect(sentBody(1))->toBe($expected);
    })->with([
        [true, ['org_id' => 20]],
        [[['field' => 'org_id']], ['org_id' => 20]],
        [['field' => HASH], ['custom_fields' => [HASH => 20]]],
    ]);

    it('leaves an existing link alone', function () {
        hubspot(pd(person(5, ['org_id' => 20])));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(1);
    });

    it('refuses links that Pipedrive does not have', function () {
        hubspot(pd(person(5)));
        pipedrive($this->user, ['name' => 'name'])->load('5')->associate('deal', '1');
    })->throws(ConfigurationException::class);
});

describe('values', function () {
    it('keeps types strict', function () {
        $quote = new Quote([
            'title' => 'Big deal', 'value' => '12.50', 'stage' => '3', 'closes' => new DateTimeImmutable('2026-03-04 01:00', new DateTimeZone('+02:00')),
            'won' => new DateTimeImmutable('2026-03-04 01:00', new DateTimeZone('+02:00')), 'money' => ['value' => 5, 'currency' => 'EUR'], 'empty' => null,
        ]);
        hubspot(pd(['id' => 1], 201));
        pipedrive($quote, [
            'title' => 'title', 'value' => 'value', 'stage' => 'stage_id', 'closes' => 'expected_close_date', 'won' => 'won_time', 'money' => HASH, 'empty' => 'lost_reason',
        ])->create();
        expect(sent())->toBe(['POST ' . PD . 'deals']);
        expect(sentBody(0))->toBe([
            'title' => 'Big deal', 'value' => 12.5, 'stage_id' => 3, 'expected_close_date' => '2026-03-04', 'won_time' => '2026-03-03T23:00:00Z',
            'custom_fields' => [HASH => ['value' => 5, 'currency' => 'EUR']],
        ]);
    });

    it('sees equal values as equal', function (mixed $local, string $property, mixed $remote) {
        $record = $property === HASH ? ['custom_fields' => [HASH => $remote]] : [$property => $remote];
        hubspot(pd(['id' => 1] + $record));
        pipedrive(new Quote(['x' => $local]), ['x' => $property])->load('1')->update();
        expect(sent())->toHaveCount(1);
    })->with([
        ['12.50', 'value', 12.5],
        [[3, 1], 'label_ids', [1, 3]],
        ['Main St 1', 'address', ['value' => 'Main St 1', 'country' => 'NL']],
        [['value' => 5, 'currency' => 'EUR'], HASH, ['value' => 5.0, 'currency' => 'EUR']],
        [true, 'is_archived', true],
    ]);

    it('leaves empty values alone, unless configured to clear them', function () {
        $quote = new Quote(['title' => null]);
        hubspot(pd(['id' => 1, 'lost_reason' => 'Price']));
        $crm = pipedrive($quote, ['title' => 'lost_reason'])->load('1')->update();
        expect(sent())->toHaveCount(1);

        config(['sync_modeltocrm.api.providers.pipedrive.clear_null_values' => true]);
        hubspot(pd(['id' => 1]));
        $crm->update();
        expect(sentBody(1))->toBe(['lost_reason' => null]);
    });

    it('clears only the primary email', function () {
        config(['sync_modeltocrm.api.providers.pipedrive.clear_null_values' => true]);
        $this->user->email = null;
        hubspot(pd(person(5, ['emails' => emails('jane@example.com', 'private@example.com')])), pd(person(5)));
        pipedrive($this->user, ['email' => 'email'])->load('5')->update();
        expect(sentBody(1))->toBe(['emails' => [['value' => 'private@example.com', 'label' => 'home', 'primary' => true]]]);
    });

    it('rejects a list for a single email', fn () => pipedrive(new Quote(['x' => ['a', 'b']]), ['x' => 'email']))->throws(ConfigurationException::class);
});

describe('failures', function () {
    it('never creates a record when loading failed', function ($response) {
        mapToPipedrive($this->user, '5', 'person');
        config(['sync_modeltocrm.http.max_retries' => 0, 'sync_modeltocrm.throw_exceptions' => true]);
        FakeHubSpotController::$mock->append($response);
        expect(fn () => $this->user->syncToCrm())->toThrow(CrmApiException::class);
        expect(sent())->toBe(['GET ' . PD . 'persons/5']);
    })->with([
        fn () => pdError(401),
        fn () => pdError(429),
        fn () => pdError(500),
        fn () => new Response(200, [], '<html>'),
        fn () => new Response(302, ['Location' => 'https://elsewhere.test']),
        fn () => new ConnectException('Timeout', new Request('GET', 'x')),
    ]);

    it('retries rate limits, but not a create after a server error', function () {
        // the history has every request once, and afterEach() checks that all four responses were used
        hubspot(pdError(429), pdError(503), pdFound(), pdError(502));
        $this->user->syncToCrm();
        expect(sent())->toBe(['GET ' . PD . 'persons/search', 'POST ' . PD . 'persons']);
    });

    it('waits for the rate limit window', function () {
        $crm = new FakePipedriveController();
        expect($crm->realRetryDelay(1, new Response(429, ['x-ratelimit-reset' => '2'])))->toBe(2000);
        expect($crm->realRetryDelay(1, new Response(429, ['x-ratelimit-reset' => '9000'])))->toBe(10000);
    });

    it('never logs or throws property values', function () {
        config(['sync_modeltocrm.logging.level' => 3, 'sync_modeltocrm.throw_exceptions' => true]);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        hubspot(pdFound(), pd(person(5), 201), pd(person(5, ['name' => 'Old'])), pdError(400));
        $this->user->syncToCrm();
        try {
            $this->user->syncToCrm();
        } catch (CrmApiException $e) {
            $logged[] = $e->getMessage();
        }
        expect(end($logged))->toBe('Pipedrive could not update the person. Status: 400.');
        expect(implode("\n", $logged))->not->toContain('jane@example.com')->not->toContain('Jane')->not->toContain('pipedrive-token');
    });

    it('needs a valid configuration', function () {
        config(['sync_modeltocrm.api.providers.pipedrive.sandbox.access_token' => null]);
        expect(fn () => pipedrive($this->user, []))->toThrow(CrmApiException::class);
        expect(fn () => (new FakePipedriveController())->connect('nope'))->toThrow(ConfigurationException::class);
        expect(fn () => (new FakePipedriveController())->load('1'))->toThrow(SyncModelToCrmException::class);
    });

    it('does not support other object types', function () {
        $this->user->syncModelCrmRelatedObject = 'ticket';
        $this->user->syncToCrm();
    })->throws(ConfigurationException::class);
});

describe('together with HubSpot', function () {
    beforeEach(function () {
        $this->user->syncModelCrmPropertyMapping['hubspot'] = ['name' => 'firstname', 'email' => 'email'];
        $this->user->syncModelCrmUniqueSearch['hubspot'] = ['email' => 'email'];
        $this->user->syncModelCrmRelatedObject = ['pipedrive' => 'person', 'hubspot' => 'contact'];
    });

    it('syncs one model to both', function () {
        hubspot(pdFound(), pd(person(5), 201), found(), record('501', [], 201));
        $this->user->syncToCrm();
        expect(SmtcExternalKeyLookup::orderBy('id')->get(['ext_provider', 'ext_object_type', 'ext_object_id'])->toArray())->toBe([
            ['ext_provider' => 'pipedrive', 'ext_object_type' => 'person', 'ext_object_id' => '5'],
            ['ext_provider' => 'hubspot', 'ext_object_type' => 'contact', 'ext_object_id' => '501'],
        ]);
    });

    it('continues with HubSpot when Pipedrive fails', function () {
        hubspot(pdError(401), found(), record('501', [], 201));
        $this->user->syncToCrm();
        expect(pdCrmId($this->user))->toBeNull();
        expect(crmId($this->user))->toBe('501');
    });
});
