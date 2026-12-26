<?php

use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Model;
use Wazza\SyncModelToCrm\Exceptions\SyncModelToCrmException;
use Wazza\SyncModelToCrm\Helpers\CrmObjectType;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;

enum Plan: string
{
    case Pro = 'pro_plan';
}

class Order extends Model
{
    protected $guarded = [];
    protected $casts = ['closed_on' => 'date', 'paid_at' => 'datetime', 'plan' => Plan::class, 'tags' => 'array', 'vip' => 'boolean'];
}

function provider(Model $model, array $mapping): FakeHubSpotController
{
    return (new FakeHubSpotController())->connect('sandbox')->setup($model, $mapping);
}

it('converts values to what HubSpot expects', function () {
    config(['app.timezone' => 'UTC']);
    $order = new Order([
        'closed_on' => '2026-03-04', 'paid_at' => '2026-03-04 05:06:07', 'plan' => Plan::Pro,
        'tags' => ['a', 'b'], 'vip' => false, 'total' => 12.5, 'note' => null,
    ]);
    hubspot(record('1', [], 201));
    provider($order, array_combine($keys = ['closed_on', 'paid_at', 'plan', 'tags', 'vip', 'total', 'note'], $keys))->create();

    expect(sent())->toBe(['POST /crm/v3/objects/deals']);
    expect(sentBody(0)['properties'])->toBe([
        'closed_on' => '2026-03-04', 'paid_at' => '2026-03-04T05:06:07.000Z', 'plan' => 'pro_plan',
        'tags' => 'a;b', 'vip' => 'false', 'total' => '12.5',
    ]);
});

it('converts datetimes to UTC', function () {
    $order = new Order();
    $order->setRawAttributes(['at' => new DateTimeImmutable('2026-03-04 01:00:00', new DateTimeZone('+02:00'))]);
    hubspot(record('1', [], 201));
    provider($order, ['at' => 'at'])->create();
    expect(sentBody(0)['properties'])->toBe(['at' => '2026-03-03T23:00:00.000Z']);
});

it('sends null as null, or as an empty string when configured', function (bool $clear, ?string $expected) {
    config(['sync_modeltocrm.api.providers.hubspot.clear_null_values' => $clear]);
    hubspot(record('1', ['note' => 'Hello']), record('1'));
    provider(new Order(['note' => null]), ['note' => 'note'])->load('1')->update();
    expect(sentBody(1)['properties'])->toBe(['note' => $expected]);
})->with([[false, null], [true, '']]);

it('supports custom objects', function (string $type) {
    $order = new Order(['name' => 'x']);
    $order->syncModelCrmRelatedObject = $type;
    hubspot(record('1', [], 201));
    provider($order, ['name' => 'name'])->create();
    expect(sent())->toBe(['POST /crm/v3/objects/' . $type]);
})->with(['2-3465404', 'p1234_car']);

it('exposes the search results', function () {
    hubspot(found(['5' => ['name' => 'x']]));
    $crm = provider(new Order(['name' => 'x']), ['name' => 'name'])->load(null, ['name' => 'x']);
    expect($crm->getCrmObjectTotal())->toBe(1);
    expect($crm->getCrmObjectResults())->toHaveCount(1);
    expect($crm->getCrmObjectFirstItem()['id'])->toBe('5');
    expect($crm->crmObjectLoaded())->toBeTrue();
    $crm->disconnect();
    expect($crm->connected())->toBeFalse();
});

it('refuses to update, delete or associate without a loaded record', function (string $method, array $arguments) {
    provider(new Order(['name' => 'x']), ['name' => 'name'])->{$method}(...$arguments);
})->with([['update', []], ['restore', []], ['delete', []], ['associate', ['contact', '1', []]]])->throws(SyncModelToCrmException::class);

it('waits as long as HubSpot asks, up to 10 seconds', function () {
    $crm = new FakeHubSpotController();
    expect($crm->realRetryDelay(1))->toBe(1000);
    expect($crm->realRetryDelay(2))->toBe(2000);
    expect($crm->realRetryDelay(1, new Response(429, ['Retry-After' => '3'])))->toBe(3000);
    expect($crm->realRetryDelay(1, new Response(429, ['Retry-After' => '600'])))->toBe(10000);
});

it('finds the object type by singular or plural table name', function () {
    expect(CrmObjectType::resolve(new Order(), 'hubspot'))->toBe('deal');
    expect(CrmObjectType::resolve((new Order())->setTable('user'), 'hubspot'))->toBe('contact');
    expect(CrmObjectType::resolve((new Order())->setTable('entities'), 'hubspot'))->toBe('company');
    expect(CrmObjectType::resolve((new Order())->setTable('nope'), 'hubspot'))->toBeNull();
});
