<?php

namespace Wazza\SyncModelToCrm\Tests\Fixtures;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\HubSpotController;

/**
 * The real HubSpot provider and client, but with queued responses instead of a network.
 */
class FakeHubSpotController extends HubSpotController
{
    public static ?MockHandler $mock = null;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    public static array $history = [];

    protected function httpHandler(): HandlerStack
    {
        $handler = HandlerStack::create(self::$mock);
        $handler->push(Middleware::history(self::$history));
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
