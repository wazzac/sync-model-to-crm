<?php

use Illuminate\Support\ServiceProvider;
use Wazza\SyncModelToCrm\Helpers\StringHelper;
use Wazza\SyncModelToCrm\Http\Contracts\CrmControllerInterface;
use Wazza\SyncModelToCrm\Http\Controllers\Logger\LogController;

it('should have the correct environment variables set', function () {
    expect(config('app.env'))->toBe('testing');
    expect(config('sync_modeltocrm.db.primary_key_format'))->toBe('int');
    expect(config('sync_modeltocrm.hash.algo'))->toBe('sha256');
    expect(config('sync_modeltocrm.logging.indicator'))->toBe('sync-modeltocrm');
    expect(config('sync_modeltocrm.api.provider'))->toBe('hubspot');
    expect(config('sync_modeltocrm.api.environment'))->toBe('sandbox');
    expect(config('sync_modeltocrm.api.providers.hubspot.sandbox.baseuri'))->toBe('https://api.hubapi.com/crm/v4/');
});

it('ships a config with a valid provider and safe defaults', function () {
    $config = require __DIR__ . '/../../config/sync_modeltocrm.php';
    expect(is_subclass_of($config['api']['providers']['hubspot']['controller'], CrmControllerInterface::class))->toBeTrue();
    expect($config['enabled'])->toBeTrue();
    expect($config['throw_exceptions'])->toBeFalse();
    expect($config['queue']['enabled'])->toBeFalse();
});

it('publishes the config and migrations', function (string $tag) {
    expect(ServiceProvider::pathsToPublish(null, $tag))->not->toBeEmpty();
})->with(['sync-modeltocrm-config', 'sync-modeltocrm-migrations']);

it('hashes with the configured salt', function () {
    config(['sync_modeltocrm.hash' => ['algo' => 'sha256', 'salt' => 'pepper']]);
    expect(StringHelper::hash('text'))->toBe(hash_hmac('sha256', 'text', 'pepper'));
});

it('only logs up to the configured level', function () {
    config(['sync_modeltocrm.logging.level' => 1]);
    Illuminate\Support\Facades\Log::shouldReceive('error')->once()->with('[sync-modeltocrm][id] high', []);
    $logger = new LogController('id');
    $logger->errorHigh('high');
    $logger->errorMid('mid');
    $logger->infoLow('low');
});
