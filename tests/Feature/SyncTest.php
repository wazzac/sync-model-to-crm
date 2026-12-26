<?php

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Wazza\SyncModelToCrm\Events\ModelSyncedToCrm;
use Wazza\SyncModelToCrm\Events\ModelSyncToCrmFailed;
use Wazza\SyncModelToCrm\Exceptions\ConfigurationException;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Facades\SyncModelToCrm;
use Wazza\SyncModelToCrm\Http\Controllers\CrmSyncController;
use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;
use Wazza\SyncModelToCrm\Tests\Fixtures\Entity;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;
use Wazza\SyncModelToCrm\Tests\Fixtures\User;

const CONTACTS = '/crm/v3/objects/contacts';

beforeEach(function () {
    $this->user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
});

// a test that leaves responses unused expected more requests than were sent
afterEach(fn () => expect(FakeHubSpotController::$mock->count())->toBe(0));

describe('create and update', function () {
    it('creates a record with the active rules and remembers its id', function () {
        hubspot(found(), record('501', [], 201));
        $this->user->syncToCrm();

        expect(sent())->toBe(['POST ' . CONTACTS . '/search', 'POST ' . CONTACTS]);
        expect(sentBody(0)['filterGroups'][0]['filters'])->toEqual([['propertyName' => 'email', 'value' => 'jane@example.com', 'operator' => 'EQ']]);
        expect(sentBody(1)['properties'])->toBe(['firstname' => 'Jane', 'email' => 'jane@example.com', 'hs_lead_status' => 'OPEN']);
        expect(crmId($this->user))->toBe('501');
        expect(sentRequest(0)->getHeaderLine('Authorization'))->toStartWith('Bearer ');
    });

    it('creates a record for a model without active rules', function () {
        $this->user->syncModelCrmActiveRules = null;
        hubspot(found(), record('501', [], 201));
        $this->user->syncToCrm();
        expect(sentBody(1)['properties'])->not->toHaveKey('hs_lead_status');
    });

    it('updates only the changed properties of a mapped record', function () {
        mapToCrm($this->user, '501');
        hubspot(record('501', ['firstname' => 'Old', 'email' => 'jane@example.com']), record('501'));
        $this->user->syncToCrm();

        expect(sent())->toBe(['GET ' . CONTACTS . '/501', 'PATCH ' . CONTACTS . '/501']);
        expect(sentBody(1)['properties'])->toBe(['firstname' => 'Jane']);
        expect(urldecode(sentRequest(0)->getUri()->getQuery()))->toContain('firstname')->toContain('email');
    });

    it('sends no update when nothing changed', function () {
        mapToCrm($this->user, '501');
        hubspot(record('501', ['firstname' => 'Jane', 'email' => 'jane@example.com']));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(1);
    });

    it('links to an existing record found by the unique filters', function () {
        hubspot(found(['77' => ['firstname' => 'Jane', 'email' => 'jane@example.com']]));
        $this->user->syncToCrm();
        expect(crmId($this->user))->toBe('77');
    });

    it('replaces the mapping when the record was removed from the CRM', function () {
        mapToCrm($this->user, '501');
        hubspot(hubspotError(404), found(), record('502', [], 201));
        $this->user->syncToCrm();

        expect(crmId($this->user))->toBe('502');
        expect(SmtcExternalKeyLookup::count())->toBe(1);
    });

    it('never searches with an empty filter value', function () {
        $this->user->email = null;
        hubspot(record('501', [], 201));
        $this->user->syncToCrm();
        expect(sent())->toBe(['POST ' . CONTACTS]);
    });

    it('uses the existing record when HubSpot reports a conflict', function () {
        hubspot(
            found(),
            hubspotError(409, 'Contact already exists. Existing ID: 900', 'CONFLICT'),
            record('900', ['firstname' => 'Janet', 'email' => 'jane@example.com']),
            record('900')
        );
        $this->user->syncToCrm();
        expect(sent()[3])->toBe('PATCH ' . CONTACTS . '/900');
        expect(crmId($this->user))->toBe('900');
    });

    it('only creates or only updates when asked to', function () {
        hubspot(found());
        $this->user->syncToCrmUpdate();
        hubspot(found(['77' => ['firstname' => 'Other']]));
        $this->user->syncToCrmCreate();
        expect(sent())->toBe(['POST ' . CONTACTS . '/search', 'POST ' . CONTACTS . '/search']);
    });
});

it('searches a date without a time or timezone', function () {
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Amsterdam');
    try {
        $this->user->mergeCasts(['email' => 'date']);
        $this->user->email = '1990-05-01';
        hubspot(found(), record('501', [], 201));
        $this->user->syncToCrm();
        expect(sentBody(0)['filterGroups'][0]['filters'][0]['value'])->toBe('1990-05-01');
        expect(sentBody(1)['properties']['email'])->toBe('1990-05-01');
    } finally {
        date_default_timezone_set($timezone);
    }
});

describe('simultaneous syncs', function () {
    beforeEach(function () {
        $this->entity = Entity::create(['name' => 'Acme', 'website' => 'acme.test']);
        $this->user->update(['entity_id' => $this->entity->id]);
        $this->lock = fn (string $table = 'entities', int $id = 1) => Cache::lock("sync-modeltocrm:hubspot:sandbox:$table:$id", 300);
    });

    it('locks unmapped records, and releases the locks', function () {
        $free = [];
        $check = function (string $table, Response $response) use (&$free) {
            return function () use (&$free, $table, $response) {
                $free[] = ($this->lock)($table)->get();
                return $response;
            };
        };
        FakeHubSpotController::$mock->append(
            $check('users', found()), $check('users', record('501', [], 201)),
            $check('entities', found()), $check('entities', record('20', [], 201)), $check('users', associations()), associated()
        );
        $this->user->syncToCrm();
        // the associations don't lock the main record
        expect($free)->toBe([false, false, false, false, true]);
        expect(($this->lock)('entities')->get())->toBeTrue();
    });

    it('uses a company that was created while waiting for the lock', function () {
        $done = false;
        DB::listen(function ($query) use (&$done) {
            if (!$done && str_starts_with($query->sql, 'select') && in_array('entities', $query->bindings, true)) {
                $done = true;
                mapToCrm($this->entity, '20', 'company');
            }
        });
        hubspot(found(), record('501', [], 201), associations(), associated());
        $this->user->syncToCrm();
        expect(sent()[3])->toBe('PUT /crm/v4/objects/contacts/501/associations/companies/20');
    });

    it('fails temporarily when the other sync takes too long', function () {
        Sleep::fake(syncWithCarbon: true);
        ($this->lock)()->get();
        hubspot(found(), record('501', [], 201));
        expect(fn () => app(CrmSyncController::class)->setModel($this->user)->throwOnFailure()->execute(true))
            ->toThrow(fn (CrmApiException $e) => expect($e->isRetryable())->toBeTrue()->and($e->getMessage())->toContain('Another sync'));
        expect(($this->lock)()->get())->toBeFalse();
    });

    it('does not wait inside a transaction', function () {
        ($this->lock)('users')->get();
        hubspot(found(), record('501', [], 201));
        DB::transaction(fn () => $this->user->syncToCrm(null, false));
        expect(crmId($this->user))->toBe('501');
    });

    it('syncs without a lock when the cache fails', function () {
        Cache::shouldReceive('getStore')->andReturn(new Illuminate\Cache\ArrayStore());
        Cache::shouldReceive('lock')->andThrow(new RuntimeException('Connection refused'));
        hubspot(found(), record('501', [], 201));
        $this->user->syncToCrm(null, false);
        expect(crmId($this->user))->toBe('501');
    });
});

describe('delete and restore', function () {
    beforeEach(fn () => mapToCrm($this->user, '501'));

    it('applies the soft delete rules and nothing else', function () {
        $this->user->delete();
        hubspot(record('501', ['firstname' => 'Old', 'hs_lead_status' => 'OPEN']), record('501'));
        $this->user->syncToCrmDelete();
        expect(sentBody(1)['properties'])->toBe(['hs_lead_status' => 'DELETED']);
        expect(crmId($this->user))->toBe('501');
    });

    it('archives the record of a hard deleted model', function () {
        $this->user->forceDelete();
        hubspot(record('501'), new Response(204));
        $this->user->syncToCrmDelete();
        expect(sent()[1])->toBe('DELETE ' . CONTACTS . '/501');
        expect(crmId($this->user))->toBeNull();
    });

    it('does not archive when the hard delete rule is off', function (mixed $rules) {
        $this->user->syncModelCrmDeleteRules = $rules;
        $this->user->forceDelete();
        hubspot(record('501'));
        $this->user->syncToCrmDelete();
        expect(sent())->toHaveCount(1);
        expect(crmId($this->user))->toBe('501');
    })->with([[['hard_delete' => ['hubspot' => false]]], [[]], [null]]);

    it('does not touch the record when the model is not deleted', function () {
        hubspot(record('501'));
        $this->user->syncToCrmDelete(false);
        expect(sent())->toHaveCount(1);
    });

    it('applies the active rules on restore', function () {
        hubspot(record('501', ['firstname' => 'Jane', 'email' => 'jane@example.com', 'hs_lead_status' => 'DELETED']), record('501'));
        $this->user->syncToCrmRestore(false);
        expect(sentBody(1)['properties'])->toBe(['hs_lead_status' => 'OPEN']);
    });

    it('supports models without soft deletes', function () {
        $entity = Entity::create(['name' => 'Acme', 'website' => 'acme.test']);
        $entity->syncModelCrmDeleteRules = ['hard_delete' => ['hubspot' => true]];
        config(['sync_modeltocrm.api.environment' => 'sandbox']);
        mapToCrm($entity, '9', 'company');
        $entity->delete();
        hubspot(record('9'), new Response(204));
        $entity->syncToCrmDelete();
        expect(sent()[1])->toBe('DELETE /crm/v3/objects/companies/9');
    });
});

describe('environments and providers', function () {
    beforeEach(fn () => $this->user->syncModelCrmEnvironment = ['sandbox', 'production']);

    it('syncs to every environment with its own token and mapping', function () {
        hubspot(found(), record('1', [], 201), found(), record('2', [], 201));
        $this->user->syncToCrm();
        expect([crmId($this->user), crmId($this->user, 'production')])->toBe(['1', '2']);
        expect(sentRequest(2)->getHeaderLine('Authorization'))->toBe('Bearer production-token');
    });

    it('can be limited to an environment and provider', function (string|array $environment, string|array $provider) {
        hubspot(found(), record('2', [], 201));
        $this->user->syncToCrm(null, false, $environment, $provider);
        expect(SmtcExternalKeyLookup::pluck('ext_environment')->all())->toBe(['production']);
    })->with([['production', 'hubspot'], [['production'], ['hubspot', 'other']]]);

    it('skips providers that were not requested', function () {
        $this->user->syncToCrm(null, false, null, ['pipedrive']);
        expect(sent())->toBe([]);
    });

    it('continues with the next environment after a failure', function () {
        Event::fake([ModelSyncToCrmFailed::class, ModelSyncedToCrm::class]);
        hubspot(hubspotError(401), found(), record('2', [], 201));
        $this->user->syncToCrm();
        expect(crmId($this->user, 'production'))->toBe('2');
        Event::assertDispatched(ModelSyncToCrmFailed::class, fn ($e) => $e->environment === 'sandbox' && $e->exception->getStatusCode() === 401);
        Event::assertDispatched(ModelSyncedToCrm::class, fn ($e) => $e->environment === 'production' && $e->action === 'create' && $e->crmObjectId === '2');
    });

    it('uses the host of the configured uri', function () {
        config(['sync_modeltocrm.api.providers.hubspot.production.baseuri' => 'https://proxy.test:8443/crm/v4/']);
        hubspot(found(), record('2', [], 201));
        $this->user->syncToCrm(null, false, 'production');
        expect((string) sentRequest(1)->getUri())->toBe('https://proxy.test:8443' . CONTACTS);
    });
});

describe('failures', function () {
    it('never creates a record when loading failed', function (int $status) {
        config(['sync_modeltocrm.http.max_retries' => 0]);
        mapToCrm($this->user, '501');
        hubspot(hubspotError($status));
        $this->user->syncToCrm();
        hubspot(hubspotError($status));
        $this->user->syncToCrm();
        expect(sent())->toBe(array_fill(0, 2, 'GET ' . CONTACTS . '/501'));
    })->with([401, 429, 500, 503]);

    it('throws when configured to', function () {
        config(['sync_modeltocrm.throw_exceptions' => true]);
        hubspot(hubspotError(400));
        $this->user->syncToCrm();
    })->throws(CrmApiException::class, 'HubSpot could not search the contact. Status: 400, category: ERROR, correlationId: corr-1.');

    it('lets throwOnFailure override the config', function () {
        config(['sync_modeltocrm.throw_exceptions' => true]);
        hubspot(hubspotError(400));
        app(CrmSyncController::class)->setModel($this->user)->throwOnFailure(false)->execute();
        expect(sent())->toHaveCount(1);
    });

    it('retries rate limits and server errors', function () {
        hubspot(hubspotError(429), hubspotError(503), found(), hubspotError(429), record('501', [], 201));
        $this->user->syncToCrm();
        expect(crmId($this->user))->toBe('501');
    });

    it('does not retry a create after a server error', function () {
        hubspot(found(), hubspotError(502));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(2);
    });

    it('reports a missing token without breaking the save', function () {
        Event::fake([ModelSyncToCrmFailed::class]);
        config(['sync_modeltocrm.api.providers.hubspot.sandbox.access_token' => null]);
        $this->user->syncToCrm();
        Event::assertDispatched(ModelSyncToCrmFailed::class);
    });

    it('throws configuration errors', function (Closure $breakIt) {
        $breakIt($this->user);
        expect(fn () => $this->user->syncToCrm())->toThrow(ConfigurationException::class);
    })->with([
        'unknown environment' => [fn ($user) => $user->syncModelCrmEnvironment = 'nope'],
        'unknown provider' => [fn ($user) => $user->syncModelCrmPropertyMapping = ['nope' => ['name' => 'name']]],
        'unknown object type' => [fn ($user) => $user->syncModelCrmRelatedObject = 'spaceship'],
        'controller without the contract' => [fn () => config(['sync_modeltocrm.api.providers.hubspot.controller' => stdClass::class])],
    ]);

    it('throws a temporary failure first, so that the queue retries', function (int $sandbox, int $production) {
        config(['sync_modeltocrm.http.max_retries' => 0]);
        $this->user->syncModelCrmEnvironment = ['sandbox', 'production'];
        hubspot(hubspotError($sandbox), hubspotError($production));
        expect(fn () => app(CrmSyncController::class)->setModel($this->user)->throwOnFailure()->execute())
            ->toThrow(fn (CrmApiException $e) => expect($e->getStatusCode())->toBe(503));
    })->with([[401, 503], [503, 401]]);

    it('never has property values in an exception', function () {
        hubspot(found(), hubspotError(400, 'Email address jane@example.com is invalid'));
        try {
            app(CrmSyncController::class)->setModel($this->user)->throwOnFailure()->execute();
            $this->fail('Nothing was thrown.');
        } catch (CrmApiException $e) {
            expect($e->getPrevious())->toBeNull();
            expect($e->getMessage() . $e->getTraceAsString())->not->toContain('jane@example.com');
            expect($e->getResponseBody())->toContain('jane@example.com');
        }
    });

    it('never logs property values', function () {
        config(['sync_modeltocrm.logging.level' => 3]);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        hubspot(found(), record('501', [], 201), record('501', ['firstname' => 'Old']), record('501'), hubspotError(400));
        $this->user->syncToCrm();
        $this->user->syncToCrm();
        $this->user->syncToCrm();
        expect($logged)->not->toBeEmpty();
        expect(implode("\n", $logged))->not->toContain('jane@example.com')->not->toContain('Jane');
    });
});

describe('associations', function () {
    beforeEach(function () {
        config(['sync_modeltocrm.api.environment' => 'sandbox']);
        $this->entity = Entity::create(['name' => 'Acme', 'website' => 'acme.test']);
        $this->user->update(['entity_id' => $this->entity->id]);
        mapToCrm($this->user, '1');
        $this->contact = record('1', ['firstname' => 'Jane', 'email' => 'jane@example.com']);
        $this->path = '/crm/v4/objects/contacts/1/associations/companies';
    });

    it('creates the associated record and the association', function () {
        hubspot($this->contact, found(), record('20', [], 201), associations(), associated());
        $this->user->syncToCrm();

        expect(sent())->toBe([
            'GET ' . CONTACTS . '/1',
            'POST /crm/v3/objects/companies/search',
            'POST /crm/v3/objects/companies',
            'GET ' . $this->path,
            'PUT ' . $this->path . '/20',
        ]);
        expect(sentBody(4))->toBe([['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 279]]);
        expect(crmId($this->entity))->toBe('20');
    });

    it('associates right after creating the main record', function () {
        SmtcExternalKeyLookup::query()->delete();
        mapToCrm($this->entity, '20', 'company');
        hubspot(found(), record('1', [], 201), associations(), associated());
        $this->user->syncToCrm();
        expect(sent()[3])->toBe('PUT ' . $this->path . '/20');
    });

    it('leaves a matching association alone, even with extra HubSpot types', function () {
        mapToCrm($this->entity, '20', 'company');
        hubspot($this->contact, associations(['20' => [1, 279]]));
        $this->user->syncToCrm();
        expect(sent())->toHaveCount(2);
    });

    it('adds the new association before removing obsolete ones, over all pages', function () {
        mapToCrm($this->entity, '20', 'company');
        hubspot($this->contact, associations(['30' => [279]], 'next'), associations(['31' => [279]]), associated(), new Response(204), new Response(204));
        $this->user->syncToCrm();
        expect(array_slice(sent(), 3))->toBe(['PUT ' . $this->path . '/20', 'DELETE ' . $this->path . '/30', 'DELETE ' . $this->path . '/31']);
        expect(sentRequest(1)->getUri()->getQuery())->toBe('limit=500');
        expect(sentRequest(2)->getUri()->getQuery())->toContain('after=next');
    });

    describe('with two rules for the same object type', function () {
        beforeEach(function () {
            $this->reseller = Entity::create(['name' => 'Shop', 'website' => 'shop.test']);
            $this->user->update(['reseller_id' => $this->reseller->id]);
            $rule = $this->user->syncModelCrmAssociateRules[0];
            $this->user->syncModelCrmAssociateRules = [$rule, ['assocMethod' => 'reseller'] + $rule];
            mapToCrm($this->entity, '20', 'company');
        });

        it('keeps both', function () {
            mapToCrm($this->reseller, '21', 'company');
            hubspot($this->contact, associations(['20' => [279], '21' => [279]]), associations(['20' => [279], '21' => [279]]));
            $this->user->syncToCrm();
            expect(sent())->toHaveCount(3);
        });

        it('removes nothing when one of them failed', function () {
            Event::fake([ModelSyncToCrmFailed::class]);
            hubspot($this->contact, hubspotError(400), associations(['20' => [279], '21' => [279]]));
            $this->user->syncToCrm();
            expect(sent())->toHaveCount(3);
            Event::assertDispatched(ModelSyncToCrmFailed::class);
        });
    });

    it('skips a missing relation, and all associations on delete', function () {
        $this->user->update(['entity_id' => null]);
        hubspot($this->contact);
        $this->user->refresh()->syncToCrm();

        $this->user->update(['entity_id' => $this->entity->id]);
        $this->user->delete();
        hubspot(record('1'), record('1'));
        $this->user->syncToCrmDelete();
        expect(sent())->toHaveCount(3);
    });
});

describe('the controller', function () {
    it('does not share state between syncs', function () {
        app(CrmSyncController::class)->setActions('delete')->setModel($this->user);
        $next = app(CrmSyncController::class);
        expect($next->getModel())->toBeNull();
        expect($next->getAction())->toBe(['create' => true, 'update' => true, 'delete' => false, 'restore' => false]);
    });

    it('replaces earlier actions and ignores unknown ones', function () {
        $sync = app(CrmSyncController::class)->setActions(['delete', 'nope']);
        expect($sync->getAction())->toBe(['create' => false, 'update' => false, 'delete' => true, 'restore' => false]);
        expect($sync->setActions('restore')->shouldDelete())->toBeFalse();
    });

    it('does not grow the log identifier with every model', function () {
        $sync = app(CrmSyncController::class)->setModel($this->user);
        $identifier = $sync->logger->getLogIdentifier();
        expect($sync->setModel($this->user)->logger->getLogIdentifier())->toBe($identifier);
        expect($sync->setModel(null)->getModel())->toBeNull();
    });

    it('accepts a mapping without a provider', function () {
        $sync = app(CrmSyncController::class);
        expect($sync->setPropertyMapping(['a' => 'b'])->getPropertyMapping())->toBe(['hubspot' => ['a' => 'b']]);
        expect($sync->setPropertyMapping([])->getPropertyMapping())->toBe([]);
        expect($sync->setPropertyMapping(['hubspot' => []])->getPropertyMapping())->toBe(['hubspot' => []]);
    });

    it('throws without a model', fn () => app(CrmSyncController::class)->execute())->throws(SyncModelToCrmException::class);

    it('skips models that have no mapping or were never saved', function () {
        (new User(['name' => 'New']))->syncToCrm();
        $this->user->syncModelCrmPropertyMapping = [];
        $this->user->syncToCrm();
        $this->user->syncModelCrmPropertyMapping = ['hubspot' => []];
        $this->user->syncToCrm();
        expect(sent())->toBe([]);
    });

    it('sends nothing when disabled', function () {
        config(['sync_modeltocrm.enabled' => false]);
        $this->user->syncToCrm();
        expect(sent())->toBe([]);
    });

    it('works through the facade, with a new instance for every call', function () {
        hubspot(found(), record('501', [], 201));
        SyncModelToCrm::setModel($this->user)->execute();
        expect(crmId($this->user))->toBe('501');
        expect(SyncModelToCrm::getModel())->toBeNull();
    });
});
