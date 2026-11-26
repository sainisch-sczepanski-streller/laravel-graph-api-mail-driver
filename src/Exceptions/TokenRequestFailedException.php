<?php

namespace LaravelGraphApiMailDriver\Exceptions;

use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Thrown when no access token could be obtained from login.microsoftonline.com,
 * e.g. because the client secret expired or the app registration is wrong.
 *
 * Extends SendingFailedException, so existing catch blocks keep working.
 * Error code and message come from the "error" and "error_description" fields
 * of the token endpoint response. Client secret and token are never included.
 */
class TokenRequestFailedException extends SendingFailedException{

    /**
     * Build the exception from an error response of the token endpoint.
     */
    public static function fromTokenResponse(string $message, Response $response, ?Throwable $previous = null): static{

        $body = self::jsonBody($response) ?? [];
        $errorCode = self::stringOrNull($body['error'] ?? null);

        return new static(
            self::messageWithDetails($message, $response->status(), $errorCode),
            $response->status(),
            $errorCode,
            self::stringOrNull($body['error_description'] ?? null),
            self::stringOrNull($response->header('x-ms-request-id')) ?? self::stringOrNull($body['trace_id'] ?? null),
            self::parseRetryAfter($response->header('Retry-After')),
            $previous,
        );
    }
}
