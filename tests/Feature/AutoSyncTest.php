<?php

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Jobs\SyncModelToCrmJob;
use Wazza\SyncModelToCrm\Tests\Fixtures\AutoSyncUser;
use Wazza\SyncModelToCrm\Tests\Fixtures\Entity;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;
use Wazza\SyncModelToCrm\Tests\Fixtures\User;

afterEach(fn () => expect(FakeHubSpotController::$mock->count())->toBe(0));

it('syncs the whole lifecycle of a model', function () {
    $current = ['firstname' => 'Jane', 'email' => 'jane@example.com', 'hs_lead_status' => 'OPEN'];
    $deleted = ['hs_lead_status' => 'DELETED'] + $current;

    hubspot(found(), record('501', [], 201));
    $user = AutoSyncUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    expect(crmId($user))->toBe('501');

    hubspot(record('501', $current), record('501'));
    $user->delete();
    expect(sentBody(3)['properties'])->toBe(['hs_lead_status' => 'DELETED']);

    // a restore saves the model first
    hubspot(record('501', $deleted), record('501', $deleted), record('501'));
    $user->restore();
    expect(sentBody(6)['properties'])->toBe(['hs_lead_status' => 'OPEN']);

    hubspot(record('501', $current), new Response(204));
    $user->forceDelete();
    expect(crmId($user))->toBeNull();
});

it('saves the model when the CRM is down', function () {
    hubspot(hubspotError(400));
    expect(AutoSyncUser::create(['email' => 'jane@example.com'])->exists)->toBeTrue();
});

it('includes associations on save only when configured', function () {
    config(['sync_modeltocrm.on_save.associations' => true]);
    $entity = Entity::create(['name' => 'Acme']);
    mapToCrm($entity, '20', 'company');
    hubspot(found(), record('501', [], 201), associations(), associated());
    AutoSyncUser::create(['email' => 'jane@example.com', 'entity_id' => $entity->id]);
    expect(sent())->toHaveCount(4);
});

it('queues automatic syncs when configured, except hard deletes', function () {
    Queue::fake();
    config(['sync_modeltocrm.queue' => ['enabled' => true, 'connection' => 'redis', 'queue' => 'crm']]);

    $user = AutoSyncUser::create(['email' => 'jane@example.com']);
    Queue::assertPushedOn('crm', SyncModelToCrmJob::class, fn ($job) => $job->connection === 'redis' && $job->afterCommit && !$job->associations);
    $user->delete();
    Queue::assertPushed(SyncModelToCrmJob::class, fn ($job) => $job->actions === 'delete');
    Queue::assertCount(2);

    mapToCrm($user, '501');
    hubspot(record('501'), new Response(204));
    $user->forceDelete();
    Queue::assertCount(2);
});

it('does not sync a delete that was rolled back', function (string $method) {
    $user = AutoSyncUser::withoutEvents(fn () => AutoSyncUser::create(['email' => 'jane@example.com']));
    mapToCrm($user, '501');
    try {
        DB::transaction(function () use ($user, $method) {
            $user->{$method}();
            throw new RuntimeException('Rolled back');
        });
    } catch (RuntimeException) {
    }
    expect(sent())->toBe([]);
    expect(crmId($user))->toBe('501');

    // and syncs after the commit
    hubspot(record('501'), $method === 'delete' ? record('501') : new Response(204));
    DB::transaction(function () use ($user, $method) {
        AutoSyncUser::find($user->id)->{$method}();
        expect(sent())->toBe([]);
    });
    expect(sent())->toHaveCount(2);
})->with(['delete', 'forceDelete']);

it('queues nothing when disabled', function () {
    Queue::fake();
    config(['sync_modeltocrm.enabled' => false, 'sync_modeltocrm.queue.enabled' => true]);
    AutoSyncUser::create(['email' => 'jane@example.com'])->syncToCrmQueued();
    Queue::assertNothingPushed();
});

it('runs a queued sync for a soft deleted model', function () {
    $user = User::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    mapToCrm($user, '501');
    $user->delete();
    hubspot(record('501'), record('501'));
    $user->syncToCrmQueued('delete');
    expect(sentBody(1)['properties'])->toBe(['hs_lead_status' => 'DELETED']);
});

it('lets the queue retry temporary failures only', function () {
    $user = User::create(['email' => 'jane@example.com']);

    config(['sync_modeltocrm.http.max_retries' => 0]);
    hubspot(hubspotError(503));
    expect(fn () => (new SyncModelToCrmJob($user))->handle())->toThrow(CrmApiException::class);

    hubspot(hubspotError(400));
    $job = (new SyncModelToCrmJob($user))->withFakeQueueInteractions();
    $job->handle();
    $job->assertFailedWith(CrmApiException::class);

    expect($job->middleware())->toHaveCount(1);
    expect($job->retryUntil()->getTimestamp())->toBeGreaterThan(time());
});

describe('the command', function () {
    beforeEach(function () {
        foreach (['a', 'b', 'c'] as $name) {
            User::create(['name' => $name, 'email' => $name . '@example.com']);
        }
    });

    it('syncs all records and reports failures', function () {
        hubspot(found(), record('1', [], 201), hubspotError(400), found(), record('3', [], 201));
        $this->artisan('sync-modeltocrm:sync', ['model' => User::class, '--chunk' => 2])
            ->expectsOutputToContain('2 record(s) synced, 1 failed.')
            ->assertFailed();
    });

    it('syncs selected records', function () {
        hubspot(found(), record('2', [], 201));
        $this->artisan('sync-modeltocrm:sync', ['model' => User::class, '--id' => [2], '--environment' => ['sandbox']])->assertSuccessful();
        expect(crmId(User::find(2)))->toBe('2');
    });

    it('fails when the model does not use an environment or provider', function (array $input, string $message) {
        $this->artisan('sync-modeltocrm:sync', ['model' => User::class] + $input)->expectsOutputToContain($message)->assertFailed();
    })->with([
        [['--environment' => ['production']], 'environment `production`. Available: sandbox.'],
        [['--provider' => ['hubspot', 'hubspt'], '--queue' => true], 'provider `hubspt`. Available: hubspot.'],
    ]);

    it('can queue the records', function () {
        Queue::fake();
        $this->artisan('sync-modeltocrm:sync', ['model' => User::class, '--queue' => true, '--without-associations' => true])->assertSuccessful();
        Queue::assertCount(3);
    });

    it('rejects invalid input', function (array $input) {
        $this->artisan('sync-modeltocrm:sync', $input)->assertFailed();
    })->with([
        [['model' => 'Nope']],
        [['model' => stdClass::class]],
        [['model' => Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup::class]],
        [['model' => User::class, '--chunk' => 0]],
    ]);

    it('does nothing when disabled', function () {
        config(['sync_modeltocrm.enabled' => false]);
        $this->artisan('sync-modeltocrm:sync', ['model' => User::class])->assertFailed();
    });
});
