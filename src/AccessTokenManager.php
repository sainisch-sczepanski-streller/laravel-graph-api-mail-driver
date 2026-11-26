<?php

namespace LaravelGraphApiMailDriver;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LaravelGraphApiMailDriver\Exceptions\TokenRequestFailedException;

class AccessTokenManager{

    /**
     * Renew the token this many seconds before it expires, so a token does not
     * run out between the check and the actual request (long running queue workers).
     */
    private const EXPIRY_BUFFER_SECONDS = 60;

    private ?Carbon $expires_on = null;
    private ?string $access_token = null;
    private static ?AccessTokenManager $instance = null;

    public static function getInstance(): AccessTokenManager{

        if(self::$instance === null){
            self::$instance = new AccessTokenManager();
        }

        return self::$instance;
    }

    /**
     * @param int $timeoutSeconds HTTP timeout for the token request
     *
     * @throws TokenRequestFailedException
     */
    public function getAccessToken(int $timeoutSeconds = 30): string{

        if(!$this->hasToken() || $this->isExpired()){
            $this->requestToken($timeoutSeconds);
        }

        return $this->access_token;
    }

    /**
     * Discard the cached token, e.g. after Graph answered with 401.
     * The next call of getAccessToken() requests a new one.
     */
    public function forgetToken(): void{

        $this->access_token = null;
        $this->expires_on = null;
    }

    /**
     * @throws TokenRequestFailedException
     */
    private function requestToken(int $timeoutSeconds): void{

        $this->forgetToken();

        try{
            $response = Http::asForm()
                            ->timeout($timeoutSeconds)
                            ->post('https://login.microsoftonline.com/' . config('mail.mailers.microsoft-graph-api.tenant_id') . '/oauth2/token',
                                [
                                    'client_id'     => config('mail.mailers.microsoft-graph-api.client_id'),
                                    'client_secret' => config('mail.mailers.microsoft-graph-api.client_secret'),
                                    'resource'      => 'https://graph.microsoft.com',
                                    'grant_type'    => 'client_credentials',
                                ]);
        }
        catch(ConnectionException $ex){

            Log::error('Graph Api access token could not be requested, no connection', [
                'message' => $ex->getMessage(),
            ]);

            throw new TokenRequestFailedException('Graph Api access token could not be requested, no connection', previous: $ex);
        }

        if($response->status() !== 200){

            $exception = TokenRequestFailedException::fromTokenResponse(
                'Graph Api access token could not be requested',
                $response,
                $response->toException()
            );

            // Only the parsed error fields are logged, never the request (contains the client secret).
            Log::error('Graph Api access token could not be requested', [
                'status'            => $exception->getStatus(),
                'error'             => $exception->getErrorCode(),
                'error_description' => $exception->getErrorMessage(),
                'request-id'        => $exception->getRequestId(),
            ]);

            throw $exception;
        }

        $body = json_decode($response->body(), true);
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;

        if(!is_string($token) || $token === ''){

            Log::error('Graph Api access token response contains no access token', [
                'status' => $response->status(),
            ]);

            throw new TokenRequestFailedException('Graph Api access token response contains no access token', $response->status());
        }

        $this->access_token = $token;
        $this->expires_on = $this->parseExpiry($body);
    }

    private function parseExpiry(array $body): Carbon{

        if(isset($body['expires_in']) && is_numeric($body['expires_in'])){
            return Carbon::now()->addSeconds((int) $body['expires_in']);
        }

        if(isset($body['expires_on']) && is_numeric($body['expires_on'])){
            return Carbon::createFromTimestamp((int) $body['expires_on']);
        }

        // Unknown lifetime: treat as expired, so the next mail requests a fresh token.
        return Carbon::now();
    }

    private function hasToken(): bool{

        return $this->access_token !== null;
    }

    /**
     * Token counts as expired EXPIRY_BUFFER_SECONDS before its real expiry.
     */
    private function isExpired(): bool{

        return $this->expires_on === null
            || $this->expires_on->copy()->subSeconds(self::EXPIRY_BUFFER_SECONDS)->isPast();
    }
}
