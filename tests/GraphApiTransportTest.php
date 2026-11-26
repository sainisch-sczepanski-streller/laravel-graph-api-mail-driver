<?php

namespace LaravelGraphApiMailDriver\Tests;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LaravelGraphApiMailDriver\Exceptions\ConfigException;
use LaravelGraphApiMailDriver\Exceptions\SendingFailedException;
use LaravelGraphApiMailDriver\Exceptions\TokenRequestFailedException;
use LaravelGraphApiMailDriver\GraphApiTransportManager;
use Symfony\Component\Mime\Email;

class GraphApiTransportTest extends TestCase{

    private const TOKEN_URL = 'login.microsoftonline.com/*';
    private const GRAPH_URL = 'graph.microsoft.com/*';

    protected function tearDown(): void{

        Carbon::setTestNow();

        parent::tearDown();
    }

    // --- success -----------------------------------------------------------

    public function test_202_is_accepted_and_token_is_reused(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response('', 202),
        ]);

        $transport = $this->transport();
        $transport->send($this->email());
        $transport->send($this->email());

        Http::assertSentCount(3);
        Http::assertSent(fn(Request $request) => $request->url() === 'https://graph.microsoft.com/v1.0/users/sender@example.org/sendMail'
            && $request->hasHeader('Authorization', 'Bearer token-1')
            && $request['message']['toRecipients'][0]['emailAddress']['address'] === 'recipient@example.org'
            && $request['saveToSentItems'] === true);
        $this->assertSame(1, $this->tokenRequestCount());
    }

    // --- Graph errors --------------------------------------------------------

    public function test_400_with_graph_error_code(): void{

        Log::spy();

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response([
                'error' => [
                    'code'    => 'ErrorInvalidRecipients',
                    'message' => 'At least one recipient is not valid.',
                ],
            ], 400, ['request-id' => 'req-400']),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertNotInstanceOf(TokenRequestFailedException::class, $exception);
        $this->assertSame(400, $exception->getStatus());
        $this->assertSame('ErrorInvalidRecipients', $exception->getErrorCode());
        $this->assertSame('At least one recipient is not valid.', $exception->getErrorMessage());
        $this->assertSame('req-400', $exception->getRequestId());
        $this->assertNull($exception->getRetryAfter());
        $this->assertInstanceOf(RequestException::class, $exception->getPrevious());
        $this->assertStringContainsString('HTTP 400, ErrorInvalidRecipients', $exception->getMessage());

        Log::shouldHaveReceived('error')->once()->withArgs(fn($message, $context) => $message === 'Graph Api responded with error'
            && $context['status'] === 400
            && $context['request-id'] === 'req-400'
            && str_contains($context['body'], 'ErrorInvalidRecipients'));
    }

    public function test_401_discards_cached_token(): void{

        Http::fake([
            self::TOKEN_URL => Http::sequence()
                                   ->push($this->tokenBody('token-1'))
                                   ->push($this->tokenBody('token-2')),
            self::GRAPH_URL => Http::sequence()
                                   ->push(['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'Access token has expired.']], 401)
                                   ->push('', 202),
        ]);

        $transport = $this->transport();

        $exception = $this->sendAndCatch($transport);

        $this->assertSame(401, $exception->getStatus());
        $this->assertSame('InvalidAuthenticationToken', $exception->getErrorCode());
        $this->assertSame(1, $this->tokenRequestCount(), 'The driver must not retry on its own.');

        // next attempt of the application fetches a fresh token
        $transport->send($this->email());

        $this->assertSame(2, $this->tokenRequestCount());
        Http::assertSent(fn(Request $request) => str_contains($request->url(), 'graph.microsoft.com')
            && $request->hasHeader('Authorization', 'Bearer token-2'));
    }

    public function test_429_with_retry_after(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response([
                'error' => ['code' => 'ApplicationThrottled', 'message' => 'Application is over its MailboxConcurrency limit.'],
            ], 429, ['Retry-After' => '17', 'request-id' => 'req-429']),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertSame(429, $exception->getStatus());
        $this->assertSame('ApplicationThrottled', $exception->getErrorCode());
        $this->assertSame(17, $exception->getRetryAfter());
        $this->assertSame('req-429', $exception->getRequestId());
    }

    public function test_503_with_retry_after_as_http_date(): void{

        Carbon::setTestNow('2026-11-25 12:00:00');

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response([
                'error' => ['code' => 'ServiceUnavailable', 'message' => 'Service unavailable.'],
            ], 503, ['Retry-After' => gmdate(DATE_RFC7231, time() + 120)]),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertSame(503, $exception->getStatus());
        $this->assertSame('ServiceUnavailable', $exception->getErrorCode());
        $this->assertNotNull($exception->getRetryAfter());
        $this->assertGreaterThan(100, $exception->getRetryAfter());
        $this->assertLessThanOrEqual(120, $exception->getRetryAfter());
    }

    public function test_503_without_body(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response('', 503),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertSame(503, $exception->getStatus());
        $this->assertNull($exception->getErrorCode());
        $this->assertNull($exception->getErrorMessage());
        $this->assertNull($exception->getRequestId());
        $this->assertNull($exception->getRetryAfter());
    }

    public function test_non_json_body(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response('<html><body><h1>502 Bad Gateway</h1></body></html>', 502, ['Content-Type' => 'text/html']),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertSame(502, $exception->getStatus());
        $this->assertNull($exception->getErrorCode());
        $this->assertNull($exception->getErrorMessage());
        $this->assertInstanceOf(RequestException::class, $exception->getPrevious());
    }

    public function test_json_body_without_error_object(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response(['error' => 'just a string'], 500),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertSame(500, $exception->getStatus());
        $this->assertNull($exception->getErrorCode());
        $this->assertNull($exception->getErrorMessage());
    }

    // --- connection errors -------------------------------------------------

    public function test_connection_error_is_wrapped(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => fn(Request $request) => throw new ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest()),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertNotInstanceOf(TokenRequestFailedException::class, $exception);
        $this->assertNull($exception->getStatus());
        $this->assertNull($exception->getErrorCode());
        $this->assertNull($exception->getRetryAfter());
        $this->assertInstanceOf(ConnectionException::class, $exception->getPrevious());
    }

    // --- token request -----------------------------------------------------

    public function test_token_request_fails(): void{

        Log::spy();

        Http::fake([
            self::TOKEN_URL => Http::response([
                'error'             => 'invalid_client',
                'error_description' => 'AADSTS7000222: The provided client secret keys for app are expired.',
                'trace_id'          => 'trace-1',
            ], 401, ['x-ms-request-id' => 'token-req-1']),
            self::GRAPH_URL => Http::response('', 202),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertInstanceOf(TokenRequestFailedException::class, $exception);
        $this->assertSame(401, $exception->getStatus());
        $this->assertSame('invalid_client', $exception->getErrorCode());
        $this->assertStringContainsString('AADSTS7000222', $exception->getErrorMessage());
        $this->assertSame('token-req-1', $exception->getRequestId());
        $this->assertInstanceOf(RequestException::class, $exception->getPrevious());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $exception->getMessage());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $exception->getPrevious()->getMessage());

        Http::assertNotSent(fn(Request $request) => str_contains($request->url(), 'graph.microsoft.com'));

        // exactly one log line, and it is the token line (not "Graph Api responded with error")
        Log::shouldHaveReceived('error')->once();
        Log::shouldHaveReceived('error')->withArgs(fn($message, $context) => $message === 'Graph Api access token could not be requested'
            && $context['error'] === 'invalid_client'
            && !str_contains(json_encode($context), self::CLIENT_SECRET));
    }

    public function test_token_request_connection_error(): void{

        Http::fake([
            self::TOKEN_URL => fn(Request $request) => throw new ConnectException('cURL error 6: Could not resolve host', $request->toPsrRequest()),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertInstanceOf(TokenRequestFailedException::class, $exception);
        $this->assertNull($exception->getStatus());
        $this->assertInstanceOf(ConnectionException::class, $exception->getPrevious());
    }

    public function test_token_response_without_access_token(): void{

        Http::fake([
            self::TOKEN_URL => Http::response('<html>proxy error</html>', 200),
        ]);

        $exception = $this->sendAndCatch();

        $this->assertInstanceOf(TokenRequestFailedException::class, $exception);
        $this->assertSame(200, $exception->getStatus());
    }

    public function test_token_is_renewed_shortly_before_expiry(): void{

        Carbon::setTestNow('2026-11-25 12:00:00');

        Http::fake([
            self::TOKEN_URL => Http::sequence()
                                   ->push($this->tokenBody('token-1', 3600))
                                   ->push($this->tokenBody('token-2', 3600)),
            self::GRAPH_URL => Http::response('', 202),
        ]);

        $transport = $this->transport();
        $transport->send($this->email());

        // 61 seconds before expiry: still valid
        Carbon::setTestNow('2026-11-25 12:58:59');
        $transport->send($this->email());
        $this->assertSame(1, $this->tokenRequestCount());

        // within the 60 second buffer: renew
        Carbon::setTestNow('2026-11-25 12:59:30');
        $transport->send($this->email());
        $this->assertSame(2, $this->tokenRequestCount());
    }

    // --- configuration -----------------------------------------------------

    public function test_timeout_is_optional_and_validated(): void{

        new GraphApiTransportManager($this->mailerConfig() + ['timeout' => 10]);

        $this->expectException(ConfigException::class);

        new GraphApiTransportManager($this->mailerConfig() + ['timeout' => 0]);
    }

    public function test_sending_through_laravel_mailer(): void{

        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::GRAPH_URL => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied.']], 403),
        ]);

        try{
            \Illuminate\Support\Facades\Mail::raw('Hello', fn($message) => $message->from('sender@example.org')->to('recipient@example.org'));
            $this->fail('Expected SendingFailedException');
        }
        catch(SendingFailedException $exception){
            $this->assertSame(403, $exception->getStatus());
            $this->assertSame('ErrorAccessDenied', $exception->getErrorCode());
        }
    }

    // --- helpers -----------------------------------------------------------

    private function transport(): GraphApiTransportManager{

        return new GraphApiTransportManager($this->mailerConfig());
    }

    private function email(): Email{

        return (new Email())
            ->from('sender@example.org')
            ->to('recipient@example.org')
            ->subject('Test')
            ->text('Hello');
    }

    private function sendAndCatch(?GraphApiTransportManager $transport = null): SendingFailedException{

        try{
            ($transport ?? $this->transport())->send($this->email());
        }
        catch(SendingFailedException $exception){
            return $exception;
        }

        $this->fail('Expected SendingFailedException');
    }

    private function tokenBody(string $token, int $expiresIn = 3599): array{

        return [
            'token_type'   => 'Bearer',
            'expires_in'   => (string) $expiresIn,
            'expires_on'   => (string) (Carbon::now()->getTimestamp() + $expiresIn),
            'resource'     => 'https://graph.microsoft.com',
            'access_token' => $token,
        ];
    }

    private function tokenResponse(): \GuzzleHttp\Promise\PromiseInterface{

        return Http::response($this->tokenBody('token-1'));
    }

    private function tokenRequestCount(): int{

        return Http::recorded(fn(Request $request) => str_contains($request->url(), 'login.microsoftonline.com'))->count();
    }
}
