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
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeZohoController;
use Wazza\SyncModelToCrm\Tests\Fixtures\User;

class Van extends Model
{
    protected $guarded = [];
    public $syncModelCrmRelatedObject = 'Vans';
}

function zToken(string $token = 'z-token'): Response
{
    return json(['access_token' => $token, 'api_domain' => 'https://sandbox.zohoapis.eu', 'token_type' => 'Bearer', 'expires_in' => 3600]);
}

function zField(string $name, string $type, ?string $module = null, bool $custom = false): array
{
    return ['api_name' => $name, 'data_type' => $type, 'custom_field' => $custom, 'lookup' => $module ? ['module' => ['api_name' => $module]] : []];
}

function zFields(array ...$extra): Response
{
    return json(['fields' => [
        zField('Last_Name', 'text'), zField('Email', 'email'), zField('Status', 'picklist'),
        zField('Account_Name', 'lookup', 'Accounts'), zField('Reseller', 'lookup', 'Accounts', true), ...$extra,
    ]]);
}

function zRecord(string $id, array $fields = []): array
{
    return ['id' => $id] + $fields + ['Last_Name' => 'Jane', 'Email' => 'jane@example.com', 'Status' => null];
}

function zFound(array $records, bool $more = false): Response
{
    return json(['data' => $records, 'info' => ['count' => count($records), 'more_records' => $more]]);
}

function zNone(): Response
{
    return new Response(204);
}

function zOk(string $id = '100', int $status = 200): Response
{
    return json(['data' => [['code' => 'SUCCESS', 'details' => ['id' => $id], 'message' => 'done', 'status' => 'success']]], $status);
}

function zError(int $status, string $code, string $message = 'Something went wrong'): Response
{
    return json(['code' => $code, 'details' => [], 'message' => $message, 'status' => 'error'], $status);
}

function zoho(Model $model, array $mapping): FakeZohoController
{
    return (new FakeZohoController())->connect('sandbox')->setup($model, $mapping);
}

function zCrmId(Model $model): ?string
{
    return SmtcExternalKeyLookup::object($model->getTable(), (string) $model->getKey())->where('ext_provider', 'zohocrm')->value('ext_object_id');
}

function mapToZoho(Model $model, string $id, string $type): void
{
    SmtcExternalKeyLookup::updateKeyLookup((string) $model->getKey(), $model->getTable(), 'zohocrm', 'sandbox', $type, $id);
}

/** The requests after the login and the field list */
function zSent(): array
{
    return array_map(fn ($request) => str_replace('/crm/v8/', '', $request), array_slice(sent(), 2));
}

beforeEach(function () {
    $this->user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->user->syncModelCrmPropertyMapping = ['zohocrm' => ['name' => 'Last_Name', 'email' => 'Email']];
    $this->user->syncModelCrmUniqueSearch = ['zohocrm' => ['email' => 'Email']];
    $this->user->syncModelCrmActiveRules = ['zohocrm' => ['Status' => 'Active']];
    $this->user->syncModelCrmDeleteRules = ['soft_delete' => ['zohocrm' => ['Status' => 'Deleted']], 'hard_delete' => ['zohocrm' => true]];
    $this->user->syncModelCrmAssociateRules = [['assocMethod' => 'entity', 'provider' => ['zohocrm' => true]]];
});

afterEach(fn () => expect(FakeHubSpotController::$mock->count())->toBe(0));

describe('create and update', function () {
    it('logs in and creates a contact with the active rules', function () {
        hubspot(zToken(), zFields(), zNone(), zOk('100', 201));
        $this->user->syncToCrm();

        expect(sent())->toBe(['POST /oauth/v2/token', 'GET /crm/v8/settings/fields', 'POST /crm/v8/coql', 'POST /crm/v8/Contacts']);
        parse_str((string) sentRequest(0)->getBody(), $login);
        expect($login)->toBe(['grant_type' => 'refresh_token', 'client_id' => 'client', 'client_secret' => 'zoho-secret', 'refresh_token' => 'zoho-refresh']);
        expect(sentRequest(0)->getUri()->getHost())->toBe('accounts.zoho.eu');
        expect(sentRequest(3)->getUri()->getHost())->toBe('sandbox.zohoapis.eu');
        expect(sentRequest(3)->getHeaderLine('Authorization'))->toBe('Zoho-oauthtoken z-token');
        expect(sentBody(2)['select_query'])->toBe("select Last_Name, Email, Status from Contacts where Email = 'jane@example.com' order by id asc limit 200");
        expect(sentBody(3))->toBe(['data' => [['Last_Name' => 'Jane', 'Email' => 'jane@example.com', 'Status' => 'Active']]]);
        expect(zCrmId($this->user))->toBe('100');
    });

    it('updates only what changed, and caches the token and fields', function () {
        mapToZoho($this->user, '100', 'contact');
        hubspot(zToken(), zFields(), zFound([zRecord('100', ['Last_Name' => 'Old'])]), zOk());
        $this->user->syncToCrm();
        expect(zSent())->toBe(['GET Contacts', 'PUT Contacts/100']);
        parse_str(sentRequest(2)->getUri()->getQuery(), $query);
        expect($query)->toBe(['ids' => '100', 'fields' => 'Last_Name,Email,Status']);
        expect(sentBody(3))->toBe(['data' => [['Last_Name' => 'Jane']]]);

        hubspot(zFound([zRecord('100')]));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(5);
    });

    it('searches again when the mapped record is gone', function () {
        mapToZoho($this->user, '100', 'contact');
        hubspot(zToken(), zFields(), zNone(), zFound([zRecord('200')]));
        $this->user->syncToCrm();
        expect(zCrmId($this->user))->toBe('200');
    });

    it('also loads converted leads', function () {
        $lead = new Van(['name' => 'Jane']);
        $lead->syncModelCrmRelatedObject = 'lead';
        hubspot(zToken(), zFields(), zNone());
        zoho($lead, ['name' => 'Last_Name'])->load('1');
        expect(sentRequest(2)->getUri()->getQuery())->toContain('converted=both');
    });

    it('splits a request with more than 50 fields', function () {
        $names = array_map(fn ($i) => 'F' . $i, range(1, 60));
        hubspot(
            zToken(), zFields(...array_map(fn ($name) => zField($name, 'text'), $names)),
            zFound([['id' => '1', 'F1' => 'a']]), zFound([['id' => '1', 'F60' => 'b']])
        );
        $crm = zoho(new Van(), array_combine($names, $names))->load('1');
        expect($crm->getCrmObjectItem())->toBe(['id' => '1', 'F1' => 'a', 'F60' => 'b']);
    });
});

describe('searching', function () {
    it('writes every type the way COQL wants it', function (string $type, mixed $value, string $expected) {
        hubspot(zToken(), zFields(zField('F', $type)), zNone());
        zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load(null, ['F' => $value]);
        expect(sentBody(2)['select_query'])->toContain(' where F ' . $expected . ' order by');
    })->with([
        ['text', 5, "= '5'"],
        ['integer', '5', '= 5'],
        ['bigint', '123456789012345678', '= 123456789012345678'],
        ['boolean', 1, "= 'true'"],
        ['date', '2026-03-04 10:00:00', "= '2026-03-04'"],
        ['datetime', '2026-03-04T01:00:00+02:00', "= '2026-03-04T01:00:00+02:00'"],
        ['lookup', 12, "= '12'"],
        'quote' => ['text', "O'Neil", "like '%Neil%'"],
        'injection' => ['text', "x' or id is not null or F = '\\", "like '%or id is not null or F =%'"],
    ]);

    it('puts every pair of conditions in brackets', function () {
        hubspot(zToken(), zFields(), zNone());
        zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load(null, ['Last_Name' => 'a', 'Email' => 'b', 'Status' => 'c']);
        expect(sentBody(2)['select_query'])->toContain("where ((Last_Name = 'a' and Email = 'b') and Status = 'c') order");
    });

    it('only accepts a record that really matches', function () {
        hubspot(zToken(), zFields(), zFound([zRecord('1', ['Last_Name' => 'McNeil']), zRecord('2', ['Last_Name' => "o'neil"])]));
        $crm = zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load(null, ['Last_Name' => "O'Neil"]);
        expect($crm->getCrmObjectItem()['id'])->toBe('2');
        expect($crm->getCrmObjectTotal())->toBe(1);
    });

    it('does not create a record when there were too many to compare', function () {
        hubspot(zToken(), zFields(), zFound([zRecord('1', ['Last_Name' => 'McNeil'])], true));
        zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load(null, ['Last_Name' => "O'Neil"]);
    })->throws(CrmApiException::class, 'Too many similar');

    it('refuses values that can not be searched', function (string $type, mixed $value) {
        hubspot(zToken(), zFields(zField('F', $type)));
        zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load(null, ['F' => $value]);
    })->with([['integer', '1 or id is not null'], ['bigint', 'x'], ['text', "'"]])->throws(CrmApiException::class, 'The value of the unique search property');

    it('refuses fields that can not be searched', function () {
        hubspot(zToken(), zFields(zField('F', 'multiselectpicklist')));
        zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load(null, ['F' => ['a']]);
    })->throws(ConfigurationException::class);

    it('never searches with an empty value', function () {
        hubspot(zToken(), zFields());
        $crm = zoho(new Van(['name' => 'x']), ['name' => 'Last_Name']);
        expect($crm->load(null, ['Last_Name' => 'x', 'Email' => ''])->crmObjectItemLoaded())->toBeFalse();
        expect($crm->load()->crmObjectItemLoaded())->toBeFalse();
    });

    it('looks again for a new field, and rejects an unknown one', function () {
        hubspot(zToken(), zFields(), zFields(zField('New', 'text')));
        zoho(new Van(['name' => 'x']), ['name' => 'New']);

        hubspot(zFields());
        expect(fn () => zoho(new Van(['name' => 'x']), ['name' => 'Nope from Users']))->toThrow(CrmApiException::class, 'has no field');
    });
});

describe('delete and restore', function () {
    beforeEach(fn () => mapToZoho($this->user, '100', 'contact'));

    it('applies the soft delete and active rules', function () {
        $this->user->delete();
        hubspot(zToken(), zFields(), zFound([zRecord('100', ['Status' => 'Active'])]), zOk());
        $this->user->syncToCrmDelete();
        expect(sentBody(3)['data'])->toBe([['Status' => 'Deleted']]);

        $this->user->restore();
        hubspot(zFound([zRecord('100', ['Status' => 'Deleted'])]), zOk());
        $this->user->syncToCrmRestore(false);
        expect(sentBody(5)['data'])->toBe([['Status' => 'Active']]);
    });

    it('deletes the record of a hard deleted model, if the rule is on', function (bool $rule) {
        $this->user->syncModelCrmDeleteRules = ['hard_delete' => ['zohocrm' => $rule]];
        $this->user->forceDelete();
        hubspot(zToken(), zFields(), zFound([zRecord('100')]), ...($rule ? [zOk()] : []));
        $this->user->syncToCrmDelete();
        expect(zSent())->toBe($rule ? ['GET Contacts', 'DELETE Contacts/100'] : ['GET Contacts']);
        expect(zCrmId($this->user))->toBe($rule ? null : '100');
    })->with([true, false]);
});

describe('associations', function () {
    beforeEach(function () {
        $entity = Entity::create(['name' => 'Acme']);
        $this->user->update(['entity_id' => $entity->id]);
        mapToZoho($this->user, '100', 'contact');
        // `company` is an alias of `account`
        mapToZoho($entity, '900', 'company');
    });

    it('links a contact to its account with the standard field', function () {
        hubspot(zToken(), zFields(), zFound([zRecord('100')]), zFound([['id' => '100', 'Account_Name' => null]]), zOk());
        $this->user->syncToCrm();
        expect(sentBody(4)['data'])->toBe([['Account_Name' => ['id' => '900']]]);
    });

    it('leaves an existing link alone', function () {
        hubspot(zToken(), zFields(), zFound([zRecord('100')]), zFound([['id' => '100', 'Account_Name' => ['name' => 'Acme', 'id' => '900']]]));
        $this->user->syncToCrm();
        expect(zSent())->toHaveCount(2);
    });

    it('needs a field when there is no single match', function () {
        hubspot(zToken(), zFields(zField('Driver', 'lookup', 'Contacts', true), zField('Owner_2', 'lookup', 'Contacts', true)), zFound([['id' => '1']]));
        $crm = zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->load('1');
        expect(fn () => $crm->associate('contact', '100'))->toThrow(ConfigurationException::class, 'More than one');
        expect(fn () => $crm->associate('deal', '100'))->toThrow(ConfigurationException::class, 'No Zoho lookup');

        hubspot(zFound([['id' => '1', 'Driver' => null]]), zOk());
        $crm->associate('contact', '100', [['field' => 'Driver']]);
        expect(sentBody(4)['data'])->toBe([['Driver' => ['id' => '100']]]);
    });
});

describe('values', function () {
    it('converts to the type of the field', function () {
        $types = ['T' => 'text', 'N' => 'currency', 'I' => 'integer', 'L' => 'bigint', 'B' => 'boolean', 'D' => 'date', 'DT' => 'datetime', 'M' => 'multiselectpicklist', 'O' => 'ownerlookup', 'E' => 'text'];
        hubspot(zToken(), zFields(...array_map('zField', array_keys($types), $types)), zOk('1', 201));
        $van = new Van(['T' => 7, 'N' => '12.50', 'I' => '3', 'L' => 99, 'B' => 0, 'D' => '2026-03-04 00:00:00', 'DT' => new DateTimeImmutable('2026-03-04T05:06:07.123Z'), 'M' => ['a', 'b'], 'O' => 5, 'E' => null]);
        zoho($van, array_combine(array_keys($types), array_keys($types)))->create();
        expect(zSent())->toBe(['POST Vans']);
        expect(sentBody(2)['data'][0])->toBe([
            'T' => '7', 'N' => 12.5, 'I' => 3, 'L' => '99', 'B' => false, 'D' => '2026-03-04', 'DT' => '2026-03-04T05:06:07+00:00', 'M' => ['a', 'b'], 'O' => ['id' => '5'],
        ]);
    });

    it('sees equal values as equal', function (string $type, mixed $local, mixed $remote) {
        hubspot(zToken(), zFields(zField('F', $type)), zFound([['id' => '1', 'F' => $remote]]));
        zoho(new Van(['x' => $local]), ['x' => 'F'])->load('1')->update();
        expect(zSent())->toHaveCount(1);
    })->with([
        ['currency', '12.50', 12.5],
        ['boolean', 1, true],
        ['datetime', new DateTimeImmutable('2026-03-04T05:06:07Z'), '2026-03-04T07:06:07+02:00'],
        ['multiselectpicklist', ['b', 'a'], ['a', 'b']],
        ['multiselectpicklist', 'b;a', ['a', 'b']],
        ['lookup', 5, ['name' => 'x', 'id' => '5']],
        ['text', 'Jane ', 'Jane'],
    ]);

    it('leaves empty values alone, unless configured to clear them', function () {
        hubspot(zToken(), zFields(), zFound([zRecord('100')]));
        $crm = zoho(new Van(['x' => null]), ['x' => 'Email'])->load('100')->update();
        expect(zSent())->toHaveCount(1);

        config(['sync_modeltocrm.api.providers.zohocrm.clear_null_values' => true]);
        hubspot(zOk());
        $crm->update();
        expect(sentBody(3)['data'])->toBe([['Email' => null]]);
    });
});

describe('authentication', function () {
    it('gets a new token when it has expired, but only once', function () {
        mapToZoho($this->user, '100', 'contact');
        hubspot(zToken('old'), zFields(), zError(401, 'INVALID_TOKEN'), zToken('new'), zFound([zRecord('100')]));
        $this->user->syncToCrm();
        expect(sentRequest(4)->getHeaderLine('Authorization'))->toBe('Zoho-oauthtoken new');

        hubspot(zError(401, 'INVALID_TOKEN'), zToken(), zError(401, 'INVALID_TOKEN'));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(8);
    });

    it('does not waste a new token on a missing scope', function () {
        hubspot(zToken(), zError(401, 'OAUTH_SCOPE_MISMATCH'));
        expect(fn () => zoho($this->user, ['name' => 'Last_Name']))->toThrow(CrmApiException::class, 'code: OAUTH_SCOPE_MISMATCH.');
    });

    it('does not store the token in plain text', function () {
        $stored = [];
        Cache::shouldReceive('get')->andReturnNull();
        Cache::shouldReceive('put')->andReturnUsing(function ($key, $value) use (&$stored) {
            $stored[] = $key . json_encode($value);
            return true;
        });
        hubspot(zToken(), zFields());
        zoho(new Van(['name' => 'x']), ['name' => 'Last_Name']);
        expect($stored)->toHaveCount(2);
        expect(implode($stored))->not->toContain('z-token')->not->toContain('zoho-secret')->not->toContain('zoho-refresh');
    });

    it('does not stop the app when the login fails', function () {
        hubspot(json(['error' => 'invalid_client']));
        $this->user->syncToCrm();
        expect(sent())->toBe(['POST /oauth/v2/token']);
    });

    it('reports a failed login', function (string $error, bool $retryable) {
        hubspot(json(['error' => $error]));
        try {
            zoho($this->user, ['name' => 'Last_Name']);
        } catch (CrmApiException $e) {
            expect($e->getMessage())->toBe('Zoho could not log in. Status: 401, code: ' . $error . '.');
            expect($e->isRetryable())->toBe($retryable);
        }
        expect(isset($e))->toBeTrue();
    })->with([['invalid_code', false], ['Access Denied', true]]);

    it('reports missing configuration', function () {
        config(['sync_modeltocrm.api.providers.zohocrm.sandbox.refresh_token' => null]);
        expect(fn () => (new FakeZohoController())->connect('sandbox'))->toThrow(CrmApiException::class);
        expect(fn () => (new FakeZohoController())->connect('nope'))->toThrow(ConfigurationException::class);
        expect(fn () => (new FakeZohoController())->load('1'))->toThrow(SyncModelToCrmException::class);
    });
});

describe('failures', function () {
    it('never creates a record when loading failed', function ($response) {
        mapToZoho($this->user, '100', 'contact');
        config(['sync_modeltocrm.http.max_retries' => 0, 'sync_modeltocrm.throw_exceptions' => true]);
        hubspot(zToken(), zFields());
        FakeHubSpotController::$mock->append($response);
        expect(fn () => $this->user->syncToCrm())->toThrow(CrmApiException::class);
        expect(zSent())->toBe(['GET Contacts']);
    })->with([
        fn () => zError(400, 'INVALID_DATA'),
        fn () => zError(404, 'INVALID_URL_PATTERN'),
        fn () => zError(429, 'TOO_MANY_REQUESTS'),
        fn () => zError(500, 'INTERNAL_ERROR'),
        fn () => new Response(200, [], '<html>'),
        fn () => new Response(200, [], '[]'),
        fn () => json(['info' => []]),
        fn () => new Response(302, ['Location' => 'https://elsewhere.test']),
        fn () => new ConnectException('Timeout', new Request('GET', 'x')),
    ]);

    it('retries a failed query, but never a create', function () {
        config(['sync_modeltocrm.throw_exceptions' => true]);
        hubspot(zToken(), zFields(), zError(503, 'X'), zNone(), zError(500, 'INTERNAL_ERROR'));
        expect(fn () => $this->user->syncToCrm())->toThrow(CrmApiException::class, 'could not create the contact. Status: 500');
    });

    it('sees a failed record in a successful response', function (int $status, string $code) {
        hubspot(zToken(), zFields(), json(['data' => [['code' => $code, 'details' => ['id' => '7'], 'message' => 'x', 'status' => 'error']]], $status));
        expect(fn () => zoho(new Van(['name' => 'x']), ['name' => 'Last_Name'])->create())
            ->toThrow(CrmApiException::class, 'Zoho could not create the Vans. Status: ' . $status . ', code: ' . $code . '.');
    })->with([[207, 'MANDATORY_NOT_FOUND'], [200, 'INVALID_DATA'], [400, 'DUPLICATE_DATA']]);

    it('never logs property values or credentials', function () {
        config(['sync_modeltocrm.logging.level' => 3]);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        hubspot(zToken(), zFields(), zNone(), zOk('100', 201), zFound([zRecord('100', ['Last_Name' => 'Old'])]), zError(400, 'INVALID_DATA'));
        $this->user->syncToCrm();
        $this->user->syncToCrm();
        expect(implode("\n", $logged))->toContain('INVALID_DATA')
            ->not->toContain('jane@example.com')->not->toContain('Jane')
            ->not->toContain('z-token')->not->toContain('zoho-secret')->not->toContain('zoho-refresh');
    });

    it('does not support other object types', function () {
        $this->user->syncModelCrmRelatedObject = 'spaceship';
        $this->user->syncToCrm();
    })->throws(ConfigurationException::class);
});
