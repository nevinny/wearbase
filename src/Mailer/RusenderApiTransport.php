<?php

declare(strict_types=1);

namespace App\Mailer;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Отправка через Rusender HTTP API (транзакционные письма).
 * Зачем: SMTP-доступ у Rusender платный/требует активации, а API-ключ
 * («Транзакционные отправки → Ключ») работает на бесплатном тарифе.
 *
 * DSN: rusender+api://API_KEY@default[?key_id=4487]
 *  - key_id задан → POST /api/v1/external-mails/send/{key_id} (новый формат, Bearer)
 *  - без key_id   → POST /api/v1/external-mails/send (старый формат, X-Api-Key)
 *
 * ⚠️ Рабочая комбинация (проверено curl'ом с прода 2026-07-26, HTTP 201):
 * host `api.beta.rusender.ru` + `X-Api-Key` + путь без key_id. Тот же ключ на
 * `api.rusender.ru` (и с Bearer, и с X-Api-Key, и с /send/{key_id}) отдаёт
 * 401 «Provided API token is invalid» — поэтому beta и есть дефолтный хост.
 * Аутрич (BrandOutreachMailer) ходит туда же.
 */
final class RusenderApiTransport extends AbstractApiTransport
{
    /**
     * ⚠️ Dispatcher обязателен к передаче наверх: именно на `MessageEvent` висит
     * twig-рендерер тела (`BodyRenderer`). Без него любое `TemplatedEmail` доходит до
     * транспорта БЕЗ html/text и падает с «A message must have a text or an HTML part»
     * — то есть молча умирают все письма из EmailNotifier. Проявилось 19.07–26.07.2026, когда
     * этот транспорт стал активным DSN вместо отвалившегося SMTP (до 19.07 письма шли через
     * smtp://smtp.rusender.ru и рендерились штатно — родная фабрика dispatcher передаёт).
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly ?string $keyId = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
    }

    public function __toString(): string
    {
        return 'rusender+api://' . $this->getEndpoint();
    }

    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        $from = $email->getFrom()[0] ?? null;
        $path = $this->keyId !== null && $this->keyId !== ''
            ? "/api/v1/external-mails/send/{$this->keyId}"
            : '/api/v1/external-mails/send';

        $headers = str_starts_with($this->apiKey, 'rs_')
            ? ['Authorization' => 'Bearer ' . $this->apiKey]
            : ['X-Api-Key' => $this->apiKey];

        $lastResponse = null;
        // API принимает одного получателя на запрос
        foreach ($email->getTo() as $to) {
            $payload = [
                'mail' => [
                    'to'      => array_filter(['email' => $to->getAddress(), 'name' => $to->getName() ?: null]),
                    'from'    => array_filter(['email' => $from?->getAddress(), 'name' => $from?->getName() ?: null]),
                    'subject' => mb_substr((string) $email->getSubject(), 0, 255),
                ],
            ];
            if ($replyTo = $email->getHeaders()->get('Reply-To')) {
                $payload['mail']['headers']['Reply-To'] = $replyTo->getBodyAsString();
            }
            if ($key = $email->getHeaders()->get('X-Wearbase-Forward-Key')) {
                $payload['idempotencyKey'] = $key->getBodyAsString();
            }
            if ($campaignKey = $email->getHeaders()->get('X-Wearbase-Campaign-Key')) {
                $payload['idempotencyKey'] = $campaignKey->getBody();
                foreach (['List-Unsubscribe', 'List-Unsubscribe-Post'] as $name) {
                    $payload['mail']['headers'][$name] = $email->getHeaders()->get($name)->getBody();
                }
            }
            if ($email->getHtmlBody() !== null) {
                $payload['mail']['html'] = (string) $email->getHtmlBody();
            }
            if ($email->getTextBody() !== null) {
                $payload['mail']['text'] = (string) $email->getTextBody();
            }

            $response = $this->client->request('POST', 'https://' . $this->getEndpoint() . $path, [
                'headers' => $headers,
                'json'    => $payload,
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode >= 300) {
                $detail = '';
                try {
                    $detail = substr($response->getContent(false), 0, 300);
                } catch (\Throwable) {
                }
                throw new HttpTransportException(
                    sprintf('Rusender API error %d for "%s": %s', $statusCode, $to->getAddress(), $detail),
                    $response,
                );
            }
            if ($campaignKey) {
                $uuid = $response->toArray(false)['uuid'] ?? null;
                if (!is_string($uuid) || trim($uuid) === '') {
                    throw new HttpTransportException('RuSender did not return a task UUID', $response);
                }
                $sentMessage->setMessageId($uuid);
            }
            $lastResponse = $response;
        }

        if ($lastResponse === null) {
            throw new HttpTransportException('Rusender API: письмо без получателей', $this->client->request('GET', 'https://' . $this->getEndpoint()));
        }

        return $lastResponse;
    }

    private function getEndpoint(): string
    {
        return ($this->host ?: 'api.beta.rusender.ru') . ($this->port ? ':' . $this->port : '');
    }
}
