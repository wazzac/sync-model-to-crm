<?php

namespace Wazza\SyncModelToCrm\Tests\Fixtures;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\PipedriveController;

/**
 * The real Pipedrive provider. Shares the queued responses and the history with FakeHubSpotController,
 * so that a test can use both.
 */
class FakePipedriveController extends PipedriveController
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

    public function realRetryDelay(int $retries, ?ResponseInterface $response = null): int
    {
        return parent::retryDelay($retries, $response);
    }
}
