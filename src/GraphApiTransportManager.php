<?php

namespace LaravelGraphApiMailDriver;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LaravelGraphApiMailDriver\Exceptions\ConfigException;
use LaravelGraphApiMailDriver\Exceptions\SendingFailedException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

class GraphApiTransportManager extends AbstractTransport{

    private const DEFAULT_TIMEOUT_SECONDS = 30;

    /**
     * @throws ConfigException
     */
    public function __construct(array $config){

        $this->validateConfig($config);

        parent::__construct();
    }

    /**
     * @throws ConfigException
     */
    private function validateConfig(array $config): void{

        $validator = Validator::make($config, [
           'transport' => ['required', Rule::in(['microsoft-graph-api'])],
           'client_id' => 'required',
           'client_secret' => 'required',
           'tenant_id' => 'required',
           'saveToSentItems' => 'required|boolean',
           'timeout' => 'nullable|integer|min:1',
        ]);

        if($validator->fails()){

            throw new ConfigException($validator->messages()->messages());
        }
    }

    /**
     * @throws Exception
     * @throws SendingFailedException
     */
    protected function doSend(SentMessage $message): void{

        $rawMessage = $message->getOriginalMessage();

        if($rawMessage instanceof Message){
            $email = MessageConverter::toEmail($rawMessage);
        }
        else{
            throw new Exception('Wrong Mail Class');
        }

        $tokenManager = AccessTokenManager::getInstance();
        $timeout = $this->timeout();

        // Throws TokenRequestFailedException (a SendingFailedException) on its own.
        $accessToken = $tokenManager->getAccessToken($timeout);

        try{
            Http::withToken($accessToken)
                ->timeout($timeout)
                ->withBody($this->generateBody($email), 'application/json')
                ->post('https://graph.microsoft.com/v1.0/users/' . $this->getSenderAddress($message) . '/sendMail')
                ->throw();
        }
        catch(RequestException $ex){

            if($ex->response->status() === 401){
                // Token was rejected: drop it, so the next attempt of the application fetches a new one.
                $tokenManager->forgetToken();
            }

            Log::error('Graph Api responded with error', [
                'status'     => $ex->response->status(),
                'request-id' => $ex->response->header('request-id'),
                'body'       => $ex->response->body(),
            ]);

            throw SendingFailedException::fromGraphResponse('Graph Api responded with error', $ex->response, $ex);
        }
        catch(ConnectionException $ex){

            Log::error('Graph Api could not be reached', [
                'message' => $ex->getMessage(),
            ]);

            throw new SendingFailedException('Graph Api could not be reached: ' . $ex->getMessage(), previous: $ex);
        }
    }

    /**
     * HTTP timeout in seconds for requests to Microsoft, configurable via
     * mail.mailers.microsoft-graph-api.timeout (default 30).
     */
    private function timeout(): int{

        $timeout = config('mail.mailers.microsoft-graph-api.timeout');

        return is_numeric($timeout) && $timeout > 0 ? (int) $timeout : self::DEFAULT_TIMEOUT_SECONDS;
    }

    private function generateBody(Email $email): string{

        return json_encode([
            'message'         => [
                'subject'        => $email->getSubject(),
                'body'           => [
                    'contentType' => $email->getHtmlBody() === null ? 'Text' : 'HTML',
                    'content'     => $email->getHtmlBody() ?? $email->getTextBody()
                ],
                'toRecipients'   => $this->buildAddressArrays($email->getTo()),
                'ccRecipients'   => $this->buildAddressArrays($email->getCc()),
                'bccRecipients'  => $this->buildAddressArrays($email->getBcc()),
                'hasAttachments' => !empty($email->getAttachments()),
                'attachments'    => $this->attachAttachments($email->getAttachments())
            ],
            'saveToSentItems' => config('mail.mailers.microsoft-graph-api.saveToSentItems', true)
        ]);
    }

    private function getSenderAddress(SentMessage $message): string{

        return $message->getEnvelope()->getSender()->getAddress();
    }

    private function getRecipients(SentMessage $message): array{
        return $message->getEnvelope()->getRecipients();
    }

    private function buildAddressArrays(array $recipients): array{

        $result = [];

        foreach($recipients as $recipient){

            $result[] = [
                'emailAddress' => [
                    'address' => $recipient->getAddress()
                ],
            ];
        }

        return $result;
    }

    private function attachAttachments(array $attachments): array{

        $files = [];

        foreach($attachments as $attachment){

            $files[] = [
                '@odata.type' => '#Microsoft.graph.FileAttachment',
                'name' => $attachment->getFilename(),
                'contentBytes' => base64_encode($attachment->getBody()),
            ];
        }

        return $files;
    }

    public function __toString(): string{
        return config('mail.mailers.microsoft-graph-api.transport');
    }
}
