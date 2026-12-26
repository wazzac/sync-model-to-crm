<?php

namespace Wazza\SyncModelToCrm\Tests;

use GuzzleHttp\Handler\MockHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Wazza\SyncModelToCrm\Providers\SyncModelToCrmServiceProvider;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeMondayController;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakePipedriveController;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeSalesforceController;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeZohoController;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    /**
     * Setup the test environment. Without queued responses, any CRM request fails the test.
     */
    protected function setUp(): void
    {
        FakeHubSpotController::$mock = new MockHandler();
        FakeHubSpotController::$history = [];

        parent::setUp();
    }

    /**
     * Create the tables of the test models. The package loads its own migration.
     */
    protected function defineDatabaseMigrations(): void
    {
        Schema::create('entities', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('website')->nullable();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->foreignId('entity_id')->nullable();
            $table->foreignId('reseller_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    protected function getPackageProviders($app): array
    {
        return [SyncModelToCrmServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('sync_modeltocrm.api.providers.hubspot.controller', FakeHubSpotController::class);
        $app['config']->set('sync_modeltocrm.api.providers.hubspot.production.access_token', 'production-token');
        $app['config']->set('sync_modeltocrm.api.providers.pipedrive.controller', FakePipedriveController::class);
        $app['config']->set('sync_modeltocrm.api.providers.pipedrive.sandbox.access_token', 'pipedrive-token');
        $app['config']->set('sync_modeltocrm.api.providers.salesforce.controller', FakeSalesforceController::class);
        $app['config']->set('sync_modeltocrm.api.providers.salesforce.sandbox', [
            'baseuri' => 'https://acme.my.salesforce.com', 'client_id' => 'client', 'client_secret' => 'sf-secret',
        ]);
        $app['config']->set('sync_modeltocrm.api.providers.zohocrm.controller', FakeZohoController::class);
        $app['config']->set('sync_modeltocrm.api.providers.zohocrm.sandbox', [
            'baseuri' => 'https://accounts.zoho.eu', 'client_id' => 'client', 'client_secret' => 'zoho-secret', 'refresh_token' => 'zoho-refresh',
        ]);
        $app['config']->set('sync_modeltocrm.api.providers.monday.controller', FakeMondayController::class);
        $app['config']->set('sync_modeltocrm.api.providers.monday.sandbox', [
            'access_token' => 'monday-token', 'boards' => ['contact' => '11', 'account' => 22, 'deal' => '33'],
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }
}
