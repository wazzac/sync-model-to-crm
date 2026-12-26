<?php

namespace Wazza\SyncModelToCrm\Exceptions;

use Throwable;

/**
 * A request to the CRM failed.
 *
 * The message never includes the CRM's response, because it can echo personal data back.
 * Use getResponseBody() when you need it.
 */
class CrmApiException extends SyncModelToCrmException
{
    /**
     * @param string $message
     * @param int $statusCode The HTTP status code, or 0 when there was no response
     * @param string|null $responseBody The raw response body. May contain personal data!
     * @param Throwable|null $previous
     * @param bool|null $retryable `null` to decide by the status code
     */
    public function __construct(
        string $message,
        private readonly int $statusCode = 0,
        private readonly ?string $responseBody = null,
        ?Throwable $previous = null,
        private readonly ?bool $retryable = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * Get the HTTP status code (0 = no response, e.g. a timeout)
     *
     * @return int
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Get the raw response body. May contain personal data, so don't log it in production.
     *
     * @return string|null
     */
    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    /**
     * Could the same request succeed later? True for timeouts, rate limits, locks and server errors.
     *
     * @return bool
     */
    public function isRetryable(): bool
    {
        return $this->retryable ?? (
            $this->statusCode === 0
            || $this->statusCode >= 500
            || in_array($this->statusCode, [408, 409, 423, 429, 477], true)
        );
    }
}
