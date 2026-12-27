<?php

namespace GembaPay;

class GembaPayException extends \Exception
{
    /** HTTP statuses after which the same call may simply be repeated later (since 1.4.10). */
    private const RETRYABLE_STATUS = [429, 502, 503, 504];

    /** @var int|null */
    private $statusCode;

    /** @var string|null */
    private $errorCode;

    /** @var array|null */
    private $response;

    /** @var int|null */
    private $retryAfter;

    /** @var string|null */
    private $idempotencyKey;

    /**
     * @param string      $message        Human-readable message (the backend's "error")
     * @param int|null    $statusCode     HTTP status, if the API answered
     * @param string|null $errorCode      Machine code, e.g. NO_PAYMENT_METHOD, missing_scope, idempotency_key_reused
     * @param array|null  $response       Decoded error body
     * @param int|null    $retryAfter     Seconds from the Retry-After header (since 1.4.10)
     * @param string|null $idempotencyKey The Idempotency-Key the call was sent with (since 1.4.10)
     */
    public function __construct(string $message = '', ?int $statusCode = null, ?string $errorCode = null, ?array $response = null, ?\Throwable $previous = null, ?int $retryAfter = null, ?string $idempotencyKey = null)
    {
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
        $this->response = $response;
        $this->retryAfter = $retryAfter;
        $this->idempotencyKey = $idempotencyKey;
        parent::__construct($message, $statusCode ?? 0, $previous);
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function getResponse(): ?array
    {
        return $this->response;
    }

    /**
     * Seconds to wait before retrying, from the Retry-After header (429 rate_limited, 503 read_only_failover /
     * auth_unavailable …), or null when the API sent none. (since 1.4.10)
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    /**
     * The Idempotency-Key the call was sent with (createRefund, createPaymentLink, payout addresses) — also the random one
     * the SDK made when you passed none. Retry a timed-out / failed call with THIS key and it cannot happen twice. (since 1.4.10)
     */
    public function getIdempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    /**
     * true when the same call may be repeated later: no answer (network_error), 429, 502, 503, 504. (since 1.4.10)
     */
    public function isRetryable(): bool
    {
        return $this->errorCode === 'network_error' || in_array($this->statusCode, self::RETRYABLE_STATUS, true);
    }
}
