<?php

namespace LaravelGraphApiMailDriver\Exceptions;

use DateTimeImmutable;
use Exception;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Thrown when a mail could not be handed over to Microsoft Graph.
 *
 * Carries what Microsoft answered so the calling application can decide
 * whether to retry. All details are nullable: on connection errors there is
 * no response at all, and the body is not always JSON.
 */
class SendingFailedException extends Exception{

    public function __construct(
        string $message = '',
        private readonly ?int $status = null,
        private readonly ?string $errorCode = null,
        private readonly ?string $errorMessage = null,
        private readonly ?string $requestId = null,
        private readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ){
        parent::__construct($message, 0, $previous);
    }

    /**
     * Build the exception from a Graph API error response.
     * Status and error code are appended to $message, e.g. "<message> (HTTP 400, ErrorInvalidRecipients)".
     */
    public static function fromGraphResponse(string $message, Response $response, ?Throwable $previous = null): static{

        $error = self::jsonBody($response)['error'] ?? null;
        $errorCode = is_array($error) ? self::stringOrNull($error['code'] ?? null) : null;

        return new static(
            self::messageWithDetails($message, $response->status(), $errorCode),
            $response->status(),
            $errorCode,
            is_array($error) ? self::stringOrNull($error['message'] ?? null) : null,
            self::stringOrNull($response->header('request-id')),
            self::parseRetryAfter($response->header('Retry-After')),
            $previous,
        );
    }

    /**
     * HTTP status of the response, null on connection errors.
     */
    public function getStatus(): ?int{
        return $this->status;
    }

    /**
     * Error code from the response body, e.g. "ErrorInvalidRecipients" or "ApplicationThrottled".
     */
    public function getErrorCode(): ?string{
        return $this->errorCode;
    }

    /**
     * Human readable error message from the response body.
     */
    public function getErrorMessage(): ?string{
        return $this->errorMessage;
    }

    /**
     * Value of the "request-id" response header, useful for Microsoft support.
     */
    public function getRequestId(): ?string{
        return $this->requestId;
    }

    /**
     * Seconds to wait before the next attempt, taken from the "Retry-After" header.
     */
    public function getRetryAfter(): ?int{
        return $this->retryAfter;
    }

    /**
     * Decode the response body defensively. Returns null if it is empty or no JSON object.
     */
    protected static function jsonBody(Response $response): ?array{

        $decoded = json_decode($response->body(), true);

        return is_array($decoded) ? $decoded : null;
    }

    protected static function messageWithDetails(string $message, int $status, ?string $errorCode): string{

        return $message . ' (' . implode(', ', array_filter(['HTTP ' . $status, $errorCode])) . ')';
    }

    protected static function stringOrNull(mixed $value): ?string{

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Retry-After is either a number of seconds or an HTTP date.
     */
    protected static function parseRetryAfter(?string $value): ?int{

        if($value === null || trim($value) === ''){
            return null;
        }

        $value = trim($value);

        if(ctype_digit($value)){
            return (int) $value;
        }

        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value);

        if($date === false){
            return null;
        }

        return max(0, $date->getTimestamp() - time());
    }
}
