<?php

use GuzzleHttp\Psr7\Response;
use Wazza\SyncModelToCrm\Models\SmtcExternalKeyLookup;
use Wazza\SyncModelToCrm\Tests\Fixtures\FakeHubSpotController;
use Wazza\SyncModelToCrm\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Feature');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/** Queue the HubSpot responses, in the order the requests are expected */
function hubspot(Response ...$responses): void
{
    FakeHubSpotController::$mock->append(...$responses);
}

function json(array $body, int $status = 200, array $headers = []): Response
{
    return new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body));
}

/** A single CRM record */
function record(string $id, array $properties = [], int $status = 200): Response
{
    return json([
        'id' => $id,
        'properties' => (object) $properties,
        'createdAt' => '2026-01-01T00:00:00Z',
        'updatedAt' => '2026-01-01T00:00:00Z',
        'archived' => false,
    ], $status);
}

/** Search results: ['id' => [properties]] */
function found(array $records = []): Response
{
    return json([
        'total' => count($records),
        'results' => array_map(fn ($id) => json_decode((string) record((string) $id, $records[$id])->getBody()), array_keys($records)),
    ]);
}

/** Associations: ['object id' => [type ids]] */
function associations(array $associations = [], ?string $after = null): Response
{
    return json([
        'results' => array_map(fn ($id) => [
            'toObjectId' => $id,
            'associationTypes' => array_map(fn ($type) => ['category' => 'HUBSPOT_DEFINED', 'typeId' => $type, 'label' => null], $associations[$id]),
        ], array_keys($associations)),
    ] + ($after ? ['paging' => ['next' => ['after' => $after]]] : []));
}

function associated(): Response
{
    return json(['fromObjectTypeId' => '0-1', 'fromObjectId' => 1, 'toObjectTypeId' => '0-2', 'toObjectId' => 2, 'labels' => []], 201);
}

function hubspotError(int $status, string $message = 'Something went wrong', string $category = 'ERROR'): Response
{
    return json(['status' => 'error', 'message' => $message, 'category' => $category, 'correlationId' => 'corr-1'], $status);
}

/** The requests that were sent, e.g. ['POST /crm/v3/objects/contacts'] */
function sent(): array
{
    return array_map(
        fn ($entry) => $entry['request']->getMethod() . ' ' . $entry['request']->getUri()->getPath(),
        FakeHubSpotController::$history
    );
}

function sentRequest(int $index): Psr\Http\Message\RequestInterface
{
    return FakeHubSpotController::$history[$index]['request'];
}

function sentBody(int $index): array
{
    return json_decode((string) sentRequest($index)->getBody(), true);
}

/** Map a model to a CRM record */
function mapToCrm($model, string $crmId, string $type = 'contact', string $environment = 'sandbox'): void
{
    SmtcExternalKeyLookup::updateKeyLookup((string) $model->getKey(), $model->getTable(), 'hubspot', $environment, $type, $crmId);
}

function crmId($model, string $environment = 'sandbox'): ?string
{
    return SmtcExternalKeyLookup::object($model->getTable(), (string) $model->getKey())
        ->where('ext_environment', $environment)->value('ext_object_id');
}
