<?php

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Wazza\SyncModelToCrm\Exceptions\ConfigurationException;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;
use Wazza\SyncModelToCrm\Tests\Fixtures\Entity;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeSalesforceController;
use Wazza\SyncModelToCrm\Tests\Fixtures\User;

const SF = '/services/data/v68.0/';

class Ride extends Model
{
    protected $guarded = [];
    public $syncModelCrmRelatedObject = 'Ride__c';
}

function sfToken(string $token = 'sf-token'): Response
{
    return json(['access_token' => $token, 'instance_url' => 'https://acme-instance.my.salesforce.com', 'token_type' => 'Bearer']);
}

function sfFields(array $fields = []): Response
{
    $fields += ['Id' => 'id', 'LastName' => 'string', 'Email' => 'email', 'Status__c' => 'picklist', 'AccountId' => 'reference'];
    return json(['fields' => array_map(fn ($name, $type) => compact('name', 'type'), array_keys($fields), $fields)]);
}

function sfRecord(string $id, array $fields = []): array
{
    return ['attributes' => ['type' => 'Contact'], 'Id' => $id] + $fields + ['LastName' => 'Jane', 'Email' => 'jane@example.com'];
}

function sfFound(array ...$records): Response
{
    return json(['totalSize' => count($records), 'done' => true, 'records' => $records]);
}

function sfCreated(string $id): Response
{
    return json(['id' => $id, 'success' => true, 'errors' => []], 201);
}

function sfError(int $status, string $code, string $message = 'Something went wrong'): Response
{
    return json([['message' => $message, 'errorCode' => $code]], $status);
}

function done(): Response
{
    return new Response(204);
}

function salesforce(Model $model, array $mapping): FakeSalesforceController
{
    return (new FakeSalesforceController())->connect('sandbox')->setup($model, $mapping);
}

function sfCrmId(Model $model): ?string
{
    return SmtcExternalKeyLookup::object($model->getTable(), (string) $model->getKey())->where('ext_provider', 'salesforce')->value('ext_object_id');
}

function mapToSalesforce(Model $model, string $id, string $type): void
{
    SmtcExternalKeyLookup::updateKeyLookup((string) $model->getKey(), $model->getTable(), 'salesforce', 'sandbox', $type, $id);
}

function soql(int $request): string
{
    parse_str(sentRequest($request)->getUri()->getQuery(), $query);
    return $query['q'];
}

/** The requests after the login and describe */
function sfSent(): array
{
    return array_map(fn ($request) => str_replace(SF, '', $request), array_slice(sent(), 2));
}

beforeEach(function () {
    $this->user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->user->syncModelCrmPropertyMapping = ['salesforce' => ['name' => 'LastName', 'email' => 'Email']];
    $this->user->syncModelCrmUniqueSearch = ['salesforce' => ['email' => 'Email']];
    $this->user->syncModelCrmActiveRules = ['salesforce' => ['Status__c' => 'Active']];
    $this->user->syncModelCrmDeleteRules = ['soft_delete' => ['salesforce' => ['Status__c' => 'Deleted']], 'hard_delete' => ['salesforce' => true]];
    $this->user->syncModelCrmAssociateRules = [['assocMethod' => 'entity', 'provider' => ['salesforce' => true]]];
});

afterEach(fn () => expect(FakeHubSpotController::$mock->count())->toBe(0));

describe('create and update', function () {
    it('logs in and creates a contact with the active rules', function () {
        hubspot(sfToken(), sfFields(), sfFound(), sfCreated('003A'));
        $this->user->syncToCrm();

        expect(sent())->toBe([
            'POST /services/oauth2/token', 'GET ' . SF . 'sobjects/Contact/describe', 'GET ' . SF . 'query', 'POST ' . SF . 'sobjects/Contact',
        ]);
        parse_str((string) sentRequest(0)->getBody(), $login);
        expect($login)->toBe(['grant_type' => 'client_credentials', 'client_id' => 'client', 'client_secret' => 'sf-secret']);
        expect(sentRequest(0)->getUri()->getHost())->toBe('acme.my.salesforce.com');
        expect(sentRequest(3)->getUri()->getHost())->toBe('acme-instance.my.salesforce.com');
        expect(sentRequest(3)->getHeaderLine('Authorization'))->toBe('Bearer sf-token');
        expect(soql(2))->toBe("SELECT Id, LastName, Email, Status__c FROM Contact WHERE Email = 'jane@example.com' ORDER BY CreatedDate ASC LIMIT 1");
        expect(sentBody(3))->toBe(['LastName' => 'Jane', 'Email' => 'jane@example.com', 'Status__c' => 'Active']);
        expect(sfCrmId($this->user))->toBe('003A');
    });

    it('updates only what changed, and caches the token and fields', function () {
        mapToSalesforce($this->user, '003A', 'contact');
        hubspot(sfToken(), sfFields(), json(sfRecord('003A', ['LastName' => 'Old'])), done());
        $this->user->syncToCrm();
        expect(sfSent())->toBe(['GET sobjects/Contact/003A', 'PATCH sobjects/Contact/003A']);
        expect(sentBody(3))->toBe(['LastName' => 'Jane']);

        hubspot(json(sfRecord('003A')));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(5);
    });

    it('searches again when the mapped record is gone', function (string $code) {
        mapToSalesforce($this->user, '003A', 'contact');
        hubspot(sfToken(), sfFields(), sfError(404, $code), sfFound(sfRecord('003B')));
        $this->user->syncToCrm();
        expect(sfCrmId($this->user))->toBe('003B');
    })->with(['NOT_FOUND', 'ENTITY_IS_DELETED']);
});

describe('searching', function () {
    it('writes every type the way SOQL wants it', function (string $type, mixed $value, string $expected) {
        hubspot(sfToken(), sfFields(['F__c' => $type]), sfFound());
        salesforce(new Ride(['name' => 'x']), ['name' => 'LastName'])->load(null, ['F__c' => $value]);
        expect(soql(2))->toContain('WHERE F__c = ' . $expected . ' ORDER BY');
    })->with([
        'injection' => ['string', "O'Neil\\' OR Name != '", "'O\\'Neil\\\\\\' OR Name != \\''"],
        'number in a text field' => ['string', 5, "'5'"],
        'text in a number field' => ['double', '5', '5'],
        'boolean' => ['boolean', 1, 'true'],
        'date' => ['date', '2026-03-04 10:00:00', '2026-03-04'],
        'datetime' => ['datetime', new DateTimeImmutable('2026-03-04T01:00:00+02:00'), '2026-03-03T23:00:00.000Z'],
    ]);

    it('refuses a value that does not fit the type', function () {
        hubspot(sfToken(), sfFields(['F__c' => 'double']));
        salesforce(new Ride(['name' => 'x']), ['name' => 'LastName'])->load(null, ['F__c' => '1 OR Name != null']);
    })->throws(CrmApiException::class, 'not a valid double');

    it('never searches with an empty value', function () {
        hubspot(sfToken(), sfFields());
        $crm = salesforce(new Ride(['name' => 'x']), ['name' => 'LastName']);
        expect($crm->load(null, ['LastName' => 'x', 'Email' => ''])->crmObjectItemLoaded())->toBeFalse();
        expect($crm->load()->crmObjectItemLoaded())->toBeFalse();
    });

    it('looks again for a new field, and rejects an unknown one', function () {
        hubspot(sfToken(), sfFields(), sfFields(['New__c' => 'string']));
        salesforce(new Ride(['name' => 'x']), ['name' => 'New__c']);

        hubspot(sfFields());
        expect(fn () => salesforce(new Ride(['name' => 'x']), ['name' => 'Nope FROM User']))->toThrow(CrmApiException::class, 'has no field');
    });
});

describe('delete and restore', function () {
    beforeEach(fn () => mapToSalesforce($this->user, '003A', 'contact'));

    it('applies the soft delete and active rules', function () {
        $this->user->delete();
        hubspot(sfToken(), sfFields(), json(sfRecord('003A', ['Status__c' => 'Active'])), done());
        $this->user->syncToCrmDelete();
        expect(sentBody(3))->toBe(['Status__c' => 'Deleted']);

        $this->user->restore();
        hubspot(json(sfRecord('003A', ['Status__c' => 'Deleted'])), done());
        $this->user->syncToCrmRestore(false);
        expect(sentBody(5))->toBe(['Status__c' => 'Active']);
    });

    it('deletes the record of a hard deleted model, if the rule is on', function (bool $rule) {
        $this->user->syncModelCrmDeleteRules = ['hard_delete' => ['salesforce' => $rule]];
        $this->user->forceDelete();
        hubspot(sfToken(), sfFields(), json(sfRecord('003A')), ...($rule ? [done()] : []));
        $this->user->syncToCrmDelete();
        expect(end(FakeHubSpotController::$history)['request']->getMethod())->toBe($rule ? 'DELETE' : 'GET');
        expect(sfCrmId($this->user))->toBe($rule ? null : '003A');
    })->with([true, false]);
});

describe('associations', function () {
    beforeEach(function () {
        $entity = Entity::create(['name' => 'Acme']);
        $this->user->update(['entity_id' => $entity->id]);
        mapToSalesforce($this->user, '003A', 'contact');
        // `company` is an alias of `account`
        mapToSalesforce($entity, '001A', 'company');
    });

    it('links a contact to its account', function () {
        hubspot(sfToken(), sfFields(), json(sfRecord('003A')), json(['Id' => '003A', 'AccountId' => null]), done());
        $this->user->syncToCrm();
        expect(sentBody(4))->toBe(['AccountId' => '001A']);
    });

    it('leaves an existing link alone', function () {
        hubspot(sfToken(), sfFields(), json(sfRecord('003A')), json(['Id' => '003A', 'AccountId' => '001A']));
        $this->user->syncToCrm();
        expect(sfSent())->toHaveCount(2);
    });

    it('needs a field for links without a default', function () {
        hubspot(sfToken(), sfFields(['Boss__c' => 'reference']), json(['Id' => 'a01']), json(['Boss__c' => null]), done());
        $crm = salesforce(new Ride(['name' => 'x']), ['name' => 'LastName'])->load('a01');
        expect(fn () => $crm->associate('contact', '003A'))->toThrow(ConfigurationException::class);
        $crm->associate('contact', '003A', [['field' => 'Boss__c']]);
        expect(sentBody(4))->toBe(['Boss__c' => '003A']);
    });
});

describe('values', function () {
    it('converts to the type of the field', function () {
        $types = ['T__c' => 'string', 'N__c' => 'currency', 'I__c' => 'int', 'B__c' => 'boolean', 'D__c' => 'date', 'M__c' => 'multipicklist', 'E__c' => 'string'];
        hubspot(sfToken(), sfFields($types), sfCreated('a01'));
        $ride = new Ride(['T__c' => 7, 'N__c' => '12.50', 'I__c' => '3', 'B__c' => 0, 'D__c' => '2026-03-04 00:00:00', 'M__c' => ['a', 'b'], 'E__c' => null]);
        salesforce($ride, array_combine(array_keys($types), array_keys($types)))->create();
        expect(sfSent())->toBe(['POST sobjects/Ride__c']);
        expect(sentBody(2))->toBe(['T__c' => '7', 'N__c' => 12.5, 'I__c' => 3, 'B__c' => false, 'D__c' => '2026-03-04', 'M__c' => 'a;b']);
    });

    it('sees equal values as equal', function (string $type, mixed $local, mixed $remote) {
        hubspot(sfToken(), sfFields(['F__c' => $type]), json(['Id' => 'a01', 'F__c' => $remote]));
        salesforce(new Ride(['x' => $local]), ['x' => 'F__c'])->load('a01')->update();
        expect(sfSent())->toHaveCount(1);
    })->with([
        ['currency', '12.50', 12.5],
        ['boolean', 1, true],
        ['datetime', new DateTimeImmutable('2026-03-04T05:06:07Z'), '2026-03-04T05:06:07.000+0000'],
        ['multipicklist', ['b', 'a'], 'a;b'],
        ['string', 'Jane ', 'Jane'],
    ]);

    it('ignores the case of field names', function () {
        hubspot(sfToken(), sfFields(), json(sfRecord('003A')));
        salesforce(new Ride(['name' => 'Jane']), ['name' => 'lastname'])->load('003A')->update();
        expect(sfSent())->toHaveCount(1);
    });

    it('leaves empty values alone, unless configured to clear them', function () {
        hubspot(sfToken(), sfFields(), json(sfRecord('003A')));
        $crm = salesforce(new Ride(['x' => null]), ['x' => 'Email'])->load('003A')->update();
        expect(sfSent())->toHaveCount(1);

        config(['sync_modeltocrm.api.providers.salesforce.clear_null_values' => true]);
        hubspot(done());
        $crm->update();
        expect(sentBody(3))->toBe(['Email' => null]);
    });
});

describe('authentication', function () {
    it('gets a new token when it has expired, but only once', function () {
        mapToSalesforce($this->user, '003A', 'contact');
        hubspot(sfToken('old'), sfFields(), sfError(401, 'INVALID_SESSION_ID'), sfToken('new'), json(sfRecord('003A')));
        $this->user->syncToCrm();
        expect(sentRequest(4)->getHeaderLine('Authorization'))->toBe('Bearer new');

        hubspot(sfError(401, 'INVALID_SESSION_ID'), sfToken(), sfError(401, 'INVALID_SESSION_ID'));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(8);
    });

    it('does not store the token in plain text', function () {
        $stored = [];
        Cache::shouldReceive('get')->andReturnNull();
        Cache::shouldReceive('put')->andReturnUsing(function ($key, $value) use (&$stored) {
            $stored[] = $key . json_encode($value);
            return true;
        });
        hubspot(sfToken(), sfFields());
        salesforce(new Ride(['name' => 'x']), ['name' => 'LastName']);
        expect($stored)->toHaveCount(2);
        expect(implode($stored))->not->toContain('sf-token')->not->toContain('sf-secret');
    });

    it('accepts a fixed access token', function () {
        config(['sync_modeltocrm.api.providers.salesforce.sandbox' => ['baseuri' => 'https://acme.my.salesforce.com', 'access_token' => 'fixed']]);
        hubspot(sfFields());
        salesforce(new Ride(['name' => 'x']), ['name' => 'LastName']);
        expect(sentRequest(0)->getHeaderLine('Authorization'))->toBe('Bearer fixed');

        hubspot(sfError(401, 'INVALID_SESSION_ID'));
        $ride = new Ride(['name' => 'x']);
        $ride->syncModelCrmRelatedObject = 'lead';
        expect(fn () => salesforce($ride, ['name' => 'LastName']))->toThrow(CrmApiException::class);
    });

    it('does not stop the app when the login fails', function () {
        hubspot(json(['error' => 'invalid_client'], 400));
        $this->user->syncToCrm();
        expect(sent())->toBe(['POST /services/oauth2/token']);
    });

    it('reports a failed login and missing configuration', function () {
        hubspot(json(['error' => 'invalid_client', 'error_description' => 'invalid client credentials'], 400));
        expect(fn () => salesforce($this->user, ['name' => 'LastName']))->toThrow(CrmApiException::class, 'Salesforce could not log in. Status: 400, code: invalid_client.');

        config(['sync_modeltocrm.api.providers.salesforce.sandbox.baseuri' => null]);
        expect(fn () => (new FakeSalesforceController())->connect('sandbox'))->toThrow(CrmApiException::class);
        expect(fn () => (new FakeSalesforceController())->connect('nope'))->toThrow(ConfigurationException::class);
        expect(fn () => (new FakeSalesforceController())->load('1'))->toThrow(SyncModelToCrmException::class);
    });
});

describe('failures', function () {
    it('never creates a record when loading failed', function ($response) {
        mapToSalesforce($this->user, '003A', 'contact');
        config(['sync_modeltocrm.http.max_retries' => 0, 'sync_modeltocrm.throw_exceptions' => true]);
        hubspot(sfToken(), sfFields());
        FakeHubSpotController::$mock->append($response);
        expect(fn () => $this->user->syncToCrm())->toThrow(CrmApiException::class);
        expect(sfSent())->toBe(['GET sobjects/Contact/003A']);
    })->with([
        fn () => sfError(403, 'REQUEST_LIMIT_EXCEEDED'),
        fn () => sfError(500, 'UNKNOWN_EXCEPTION'),
        fn () => new Response(404, [], '<html>'),
        fn () => new Response(200, [], '<html>'),
        fn () => new Response(302, ['Location' => 'https://elsewhere.test']),
        fn () => new ConnectException('Timeout', new Request('GET', 'x')),
    ]);

    it('knows which errors are temporary', function (int $status, string $code, bool $retryable) {
        hubspot(sfToken(), sfFields(), sfError($status, $code));
        try {
            salesforce(new Ride(['name' => 'x']), ['name' => 'LastName'])->create();
        } catch (CrmApiException $e) {
            expect($e->isRetryable())->toBe($retryable);
            expect($e->getMessage())->toBe('Salesforce could not create the Ride__c. Status: ' . $status . ', code: ' . $code . '.');
        }
        expect(isset($e))->toBeTrue();
    })->with([
        [400, 'UNABLE_TO_LOCK_ROW', true],
        [403, 'REQUEST_LIMIT_EXCEEDED', true],
        [400, 'DUPLICATES_DETECTED', false],
        [403, 'INSUFFICIENT_ACCESS', false],
        [503, 'SERVER_UNAVAILABLE', true],
    ]);

    it('never logs property values or credentials', function () {
        config(['sync_modeltocrm.logging.level' => 3]);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        hubspot(sfToken(), sfFields(), sfFound(), sfCreated('003A'), json(sfRecord('003A', ['LastName' => 'Old'])), sfError(400, 'INVALID_FIELD'));
        $this->user->syncToCrm();
        $this->user->syncToCrm();
        expect(implode("\n", $logged))->toContain('INVALID_FIELD')
            ->not->toContain('jane@example.com')->not->toContain('Jane')->not->toContain('sf-token')->not->toContain('sf-secret');
    });

    it('does not support other object types', function () {
        $this->user->syncModelCrmRelatedObject = 'spaceship';
        $this->user->syncToCrm();
    })->throws(ConfigurationException::class);
});

it('syncs one model to all three CRMs', function () {
    $this->user->syncModelCrmPropertyMapping += ['hubspot' => ['email' => 'email'], 'pipedrive' => ['name' => 'name', 'email' => 'email']];
    $this->user->syncModelCrmUniqueSearch += ['hubspot' => ['email' => 'email'], 'pipedrive' => ['email' => 'email']];
    hubspot(
        sfToken(), sfFields(), sfFound(), sfCreated('003A'),
        found(), record('501', [], 201),
        json(['success' => true, 'data' => ['items' => []]]), json(['success' => true, 'data' => ['id' => 5]], 201),
    );
    $this->user->syncToCrm();
    expect(SmtcExternalKeyLookup::orderBy('id')->pluck('ext_object_id', 'ext_provider')->all())
        ->toBe(['salesforce' => '003A', 'hubspot' => '501', 'pipedrive' => '5']);
});
