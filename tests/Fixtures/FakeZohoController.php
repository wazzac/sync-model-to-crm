<?php

namespace Wazza\SyncModelToCrm\Tests\Fixtures;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\ZohoController;

/**
 * The real Zoho provider. Shares the queued responses and the history with FakeHubSpotController.
 */
class FakeZohoController extends ZohoController
{
    protected function httpHandler(): HandlerStack
    {
        $handler = HandlerStack::create(FakeHubSpotController::$mock);
        $handler->push(Middleware::history(FakeHubSpotController::$history));
        return $handler;
    }

    protected function retryDelay(int $retries, ?ResponseInterface $response = null): int
    {
        return 0;
    }
}
