<?php

namespace Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\Concerns;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use Wazza\SyncModelToCrm\Exceptions\CrmApiException;
use Wazza\SyncModelToCrm\Helpers\DateAttribute;
use Wazza\SyncModelToCrm\Http\Controllers\Logger\LogController;

use JsonException;

/**
 * Everything that isn't specific to one CRM: holding the loaded records, and an http client with
 * timeouts and safe retries. Can be used by custom providers too.
 */
trait InteractsWithCrm
{
    /**
     * The logger instance
     *
     * @var LogController
     */
    public $logger;

    /**
     * The CRM object (search result)
     *
     * @var \ArrayAccess|array|null
     */
    protected $crmObject;

    /**
     * The CRM object item (the actual record)
     *
     * @var \ArrayAccess|array|null
     */
    protected $crmObjectItem;

    /**
     * Get the CRM object (contains multiple crm records)
     * format: [
     *  'total' => 0,
     *  'results' => [],
     *  'paging' => []
     * ]
     *
     * @return \ArrayAccess|array|null
     */
    public function getCrmObject()
    {
        return $this->crmObject;
    }

    /**
     * Get the CRM object item (the single crm record)
     *
     * @return \ArrayAccess|array|null
     */
    public function getCrmObjectItem()
    {
        return $this->crmObjectItem;
    }

    // --------------------------------------------------------------
    // --- helpers
    // --------------------------------------------------------------

    /**
     * Check if the CRM object is loaded (has multiple data set)
     *
     * @return bool
     */
    public function crmObjectLoaded(): bool
    {
        return !is_null($this->crmObject);
    }

    /**
     * Check if the CRM object item is loaded (has single data set)
     *
     * @return bool
     */
    public function crmObjectItemLoaded(): bool
    {
        return !is_null($this->crmObjectItem);
    }

    /**
     * Flush the CRM object
     *
     * @return void
     */
    public function crmObjectFlush(): void
    {
        $this->crmObject = null;
    }

    /**
     * Flush the CRM object item
     *
     * @return void
     */
    public function crmObjectItemFlush(): void
    {
        $this->crmObjectItem = null;
    }

    /**
     * Get the CRM object record total
     *
     * @return int
     */
    public function getCrmObjectTotal(): int
    {
        if (!$this->crmObjectLoaded()) {
            return 0;
        }
        return $this->crmObject['total'] ?? 0;
    }

    /**
     * Get the CRM object results
     *
     * @return array
     */
    public function getCrmObjectResults(): array
    {
        if (!$this->crmObjectLoaded()) {
            return [];
        }
        return $this->crmObject['results'] ?? [];
    }

    /**
     * Get the CRM object first result
     *
     * @return \ArrayAccess|array|null
     */
    public function getCrmObjectFirstItem()
    {
        if (!$this->crmObjectLoaded()) {
            return null;
        }
        return $this->crmObject['results'][0] ?? null;
    }

    /**
     * Get the CRM object paging
     *
     * @return \ArrayAccess|array|null
     */
    public function getCrmObjectPaging()
    {
        if (!$this->crmObjectLoaded()) {
            return null;
        }
        return $this->crmObject['paging'] ?? null;
    }

    // --------------------------------------------------------------
    // --- http
    // --------------------------------------------------------------

    /**
     * Create the http client. Override this to add your own middleware.
     *
     * @param array $options Extra Guzzle options
     * @return ClientInterface
     */
    protected function httpClient(array $options = []): ClientInterface
    {
        $handler = $this->httpHandler();
        $handler->push(Middleware::retry(
            fn (int $retries, RequestInterface $request, ?ResponseInterface $response = null) =>
                $response !== null && $this->shouldRetry($retries, $request, $response),
            fn (int $retries, ?ResponseInterface $response = null) => $this->retryDelay($retries, $response)
        ), 'smtc_retry');

        return new Client($options + [
            'handler' => $handler,
            'timeout' => (float) config('sync_modeltocrm.http.timeout', 30),
            'connect_timeout' => (float) config('sync_modeltocrm.http.connect_timeout', 10),
        ]);
    }

    /**
     * Create the http handler
     *
     * @return HandlerStack
     */
    protected function httpHandler(): HandlerStack
    {
        return HandlerStack::create();
    }

    /**
     * Should a response be retried? A rate limited request was never processed, so it's always safe.
     * After a server error we can't know that, so then anything that creates a record isn't retried.
     *
     * @param int $retries
     * @param RequestInterface $request
     * @param ResponseInterface $response
     * @return bool
     */
    protected function shouldRetry(int $retries, RequestInterface $request, ResponseInterface $response): bool
    {
        if ($retries >= (int) config('sync_modeltocrm.http.max_retries', 2)) {
            return false;
        }
        if ($response->getStatusCode() === 429) {
            return true;
        }
        // the CRM recognizes a repeated request by this header, so nothing can happen twice
        if ($request->hasHeader('Idempotency-Key')) {
            return in_array($response->getStatusCode(), [409, 423, 500, 502, 503, 504], true);
        }
        // some searches are a POST as well (`/coql` is Zoho's query language)
        $repeatable = $request->getMethod() !== 'POST' || preg_match('#/(search|coql)$#', $request->getUri()->getPath());
        return $repeatable && in_array($response->getStatusCode(), [500, 502, 503, 504], true);
    }

    /**
     * Get the delay before a retry, in milliseconds. Follows the `Retry-After` header
     * (or Pipedrive's `x-ratelimit-reset`) up to 10 seconds.
     *
     * @param int $retries
     * @param ResponseInterface|null $response
     * @return int
     */
    protected function retryDelay(int $retries, ?ResponseInterface $response = null): int
    {
        $retryAfter = $response?->getHeaderLine('Retry-After') ?: $response?->getHeaderLine('x-ratelimit-reset');
        $seconds = is_numeric($retryAfter) ? (float) $retryAfter : 2 ** ($retries - 1);
        return (int) (1000 * max(0, min(10, $seconds)));
    }

    /**
     * Create the exception for a request without a response, e.g. after a timeout.
     *
     * The original exception isn't added as the previous one. Its message can have the full url with
     * personal data, and Laravel writes the whole chain to the log and the `failed_jobs` table.
     *
     * @param string $message
     * @param Throwable $e
     * @return CrmApiException
     */
    protected function noResponse(string $message, Throwable $e): CrmApiException
    {
        $this->logger->errorLow('No response: ' . $e->getMessage());
        // the number tells what went wrong, without any personal data
        $reason = preg_match('/^cURL error \d+/', $e->getMessage(), $matches) ? ' (' . $matches[0] . ')' : '';
        return new CrmApiException($message . ' Status: no response' . $reason . '.');
    }

    /**
     * Get the scheme and host of the configured uri. The provider adds the paths itself.
     *
     * @param string|null $uri
     * @return string|null
     */
    protected function host(?string $uri): ?string
    {
        $parts = parse_url((string) $uri);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Get an access token from the cache, or log in to get a new one. It's stored encrypted.
     *
     * @param string $key
     * @param bool $refresh Ignore the cached token
     * @param callable(): array{token: string, host: string} $login
     * @param int $seconds How long to keep it
     * @return array{token: string, host: string} The token, with the host to use it on
     */
    protected function cachedToken(string $key, bool $refresh, callable $login, int $seconds = 3600): array
    {
        if (!$refresh && is_string($cached = Cache::get($key))) {
            try {
                return json_decode(Crypt::decryptString($cached), true, 512, JSON_THROW_ON_ERROR);
            } catch (DecryptException | JsonException) {
                // the app key has changed, so get a new token
            }
        }

        $token = $login();
        Cache::put($key, Crypt::encryptString(json_encode($token)), $seconds);
        return $token;
    }

    /**
     * Is the attribute cast to a date without a time?
     *
     * @param Model $model
     * @param string|null $attribute
     * @return bool
     */
    protected function isDateAttribute(Model $model, ?string $attribute): bool
    {
        return DateAttribute::isDateOnly($model, $attribute);
    }
}
