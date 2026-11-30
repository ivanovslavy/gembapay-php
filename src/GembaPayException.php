<?php

namespace GembaPay;

class GembaPayException extends \Exception
{
    /** @var int|null */
    private $statusCode;

    /** @var string|null */
    private $errorCode;

    /** @var array|null */
    private $response;

    /**
     * @param string      $message    Human-readable message (the backend's "error")
     * @param int|null    $statusCode HTTP status, if the API answered
     * @param string|null $errorCode  Machine code, e.g. NO_PAYMENT_METHOD, missing_scope, idempotency_key_reused
     * @param array|null  $response   Decoded error body
     */
    public function __construct(string $message = '', ?int $statusCode = null, ?string $errorCode = null, ?array $response = null, ?\Throwable $previous = null)
    {
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
        $this->response = $response;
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
}
