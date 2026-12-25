<?php

declare(strict_types=1);

namespace App\Social\Publisher;

use App\Entity\SocialChannel;
use App\Entity\SocialPost;
use App\Service\SecretCipher;
use App\Service\Social\PublicMediaHost;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Публикация в Instagram через официальный Instagram API with Instagram Login
 * (контейнерная публикация: создать медиа-контейнер → поллинг статуса → опубликовать).
 * Хост — graph.instagram.com (не graph.facebook.com: у нас Instagram Login, без FB-страницы).
 * target канала = IG user id (из /me), токен — долгоживущий IG-токен (~60 дней, продлевается
 * кроном app:social:refresh-ig-token), хранится зашифрованным (SecretCipher).
 *
 * Graph API требует публичный URL картинки (не файл) — конвертация PNG→JPEG и заливка на
 * прод делает PublicMediaHost.
 *
 * Два режима по числу медиа:
 * - 1 картинка — одиночный контейнер (как было);
 * - 2..10 картинок — карусель: на каждый слайд свой контейнер с is_carousel_item=true,
 *   затем родительский контейнер media_type=CAROUSEL со списком children, подпись — только
 *   у родителя. Публикуется один media_publish (родителя).
 *
 * Строка CTA в подписи — «{label} — ссылка в профиле». Первый комментарий со ссылкой убран
 * (07.10.2026): ссылки в комментариях IG не кликабельны, механика не работала.
 */
class InstagramPublisher implements SocialPublisherInterface
{
    private const API_BASE = 'https://graph.instagram.com/v22.0';
    private const POLL_MAX_ATTEMPTS = 12;
    /** Видео Meta транскодирует ощутимо дольше картинки: 30×5с = до 2.5 минут. */
    private const POLL_MAX_ATTEMPTS_VIDEO = 30;
    private const POLL_SLEEP_SEC = 5;

    /** Лимит Instagram на число слайдов в карусели. */
    private const CAROUSEL_MAX_ITEMS = 10;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly SecretCipher $cipher,
        private readonly PublicMediaHost $mediaHost,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir = '',
        #[Autowire('%env(default::IG_REELS_SHARE_TO_FEED)%')]
        private readonly ?string $shareReelsToFeed = null,
        private readonly ?\Doctrine\ORM\EntityManagerInterface $em = null,
        private readonly ?\App\Service\Social\ReelsSource $source = null,
    ) {
    }

    public function platform(): string
    {
        return SocialChannel::PLATFORM_IG;
    }

    public function publish(SocialChannel $channel, SocialPost $post, array $mediaAbsPaths): string
    {
        if ($post->getExternalId() || $post->getIgPublishContainer()) {
            throw new \RuntimeException('Публикация уже запрошена. Сначала сверьте результат в Instagram.');
        }
        $paths = array_values(array_filter($mediaAbsPaths, 'is_file'));
        if ($paths === []) {
            throw new \RuntimeException('Instagram требует медиа — текстовый пост невозможен.');
        }
        if (count($paths) > self::CAROUSEL_MAX_ITEMS) {
            throw new \RuntimeException(sprintf(
                'В карусели Instagram максимум %d слайдов, передано %d — пост не публикуем, чтобы не терять слайды.',
                self::CAROUSEL_MAX_ITEMS,
                count($paths),
            ));
        }

        $igUserId = $channel->getTarget();
        if ($igUserId === '') {
            throw new \RuntimeException('У IG-канала пустой target (нужен Instagram Business Account id).');
        }

        $enc = $channel->getTokenEnc();
        if ($enc === null || $enc === '') {
            throw new \RuntimeException('У IG-канала нет токена (System User Token).');
        }
        $token = $this->cipher->decrypt($enc);

        // IG: кликабельных ссылок нет ни в подписи, ни в комментариях — ведём в профиль.
        $caption = \App\Social\IgCaption::withCtaLine((string) $post->getCaption(), $post->getCtaLabel());

        $isReels = $post->getMediaType() === SocialPost::MEDIA_REELS;

        if ($isReels) {
            $creationId = $this->createReelsContainer(
                $igUserId,
                $this->mediaHost->publicUrl($paths[0]),
                $this->coverUrl($post, $token),
                $caption,
                $token,
            );
        } elseif (count($paths) === 1) {
            $creationId = $this->createSingleContainer($igUserId, $this->mediaHost->publicJpegUrl($paths[0]), $caption, $token);
        } else {
            $creationId = $this->createCarouselContainer($igUserId, $paths, $caption, $token);
        }

        // Видео Meta транскодирует минутами, картинка готова почти сразу.
        $this->pollUntilFinished($creationId, $token, $isReels ? self::POLL_MAX_ATTEMPTS_VIDEO : self::POLL_MAX_ATTEMPTS);

        if ($post->getReelsConsentId() && !$this->source?->reviewValid($post)) {
            throw new \RuntimeException('Разрешение или версия ролика изменились до публикации.');
        }
        // После этой точки даже таймаут может означать успешный выход. Повтор только после сверки.
        $post->markPublishRequested($creationId);
        $this->em?->flush();
        try {
            return $this->publishContainer($igUserId, $creationId, $token);
        } catch (\Throwable $e) {
            throw new \RuntimeException("Неизвестен результат media_publish, проверьте контейнер {$creationId} вручную.", 0, $e);
        }
    }

    private function createSingleContainer(string $igUserId, string $imageUrl, string $caption, string $token): string
    {
        return $this->createContainer($igUserId, [
            'image_url' => $imageUrl,
            'caption'   => $caption,
        ], $token, 'media (create container)');
    }

    /** Разовое переименование оригинального аудио рилса (по докам Meta) — своё именованное аудио вместо «Original audio». */
    public const REELS_AUDIO_NAME = 'WEARBASE · Прямой бренд';

    /**
     * Reels: единственный формат IG с существенной раздачей не-подписчикам.
     *
     * share_to_feed по документации Meta: true — клип МОЖЕТ появиться и в ленте, и во вкладке
     * Reels; false — только во вкладке Reels. При этом Meta прямо оговаривает, что значение —
     * лишь подсказка: фактическое размещение решает Instagram (eligibility + алгоритм), и ни
     * true, ни false его не гарантируют. Поэтому дефолт true (максимум поверхностей), а
     * env IG_REELS_SHARE_TO_FEED=false позволяет проверить гипотезу «только вкладка Reels»
     * без правки кода.
     */
    private function createReelsContainer(string $igUserId, string $videoUrl, ?string $coverUrl, string $caption, string $token): string
    {
        $body = [
            'media_type'    => 'REELS',
            'video_url'     => $videoUrl,
            'caption'       => $caption,
            'audio_name'    => self::REELS_AUDIO_NAME,
            'share_to_feed' => $this->shareReelsToFeed === null || trim($this->shareReelsToFeed) === ''
                ? 'true'
                : (filter_var($this->shareReelsToFeed, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false'),
        ];

        // cover_url — обложка во вкладке Reels. Без неё IG берёт первый кадр клипа.
        if ($coverUrl !== null) {
            $body['cover_url'] = $coverUrl;
        }

        return $this->createContainer($igUserId, $body, $token, 'media (create reels container)');
    }

    /**
     * Публичный URL обложки из post.cover_path. Недоступная обложка не должна ронять
     * публикацию — тогда IG просто возьмёт первый кадр.
     */
    private function coverUrl(SocialPost $post, string $token): ?string
    {
        $coverPath = $post->getCoverPath();
        if ($coverPath === null || trim($coverPath) === '') {
            return null;
        }

        try {
            return $this->mediaHost->publicJpegUrl($this->projectDir . '/public_html' . $coverPath);
        } catch (\Throwable $e) {
            if ($post->getReelsConsentId()) {
                throw $e;
            }
            return null;
        }
    }

    /**
     * Карусель: сначала контейнер на каждый слайд (is_carousel_item, без подписи), потом
     * родительский CAROUSEL с children. Каждый слайд ждём до FINISHED — незавершённый
     * child ломает создание родителя.
     *
     * Поллинг слайдов последовательный: картиночные контейнеры почти всегда готовы с первого
     * запроса (без sleep), но в худшем случае тик занимает до 10×60с. Осознанный обмен —
     * тик и так под локом и запускается раз в час, а гонка за родителем стоила бы retry поста.
     *
     * @param list<string> $paths
     */
    private function createCarouselContainer(string $igUserId, array $paths, string $caption, string $token): string
    {
        $childIds = [];
        foreach ($paths as $i => $path) {
            $childId = $this->createContainer($igUserId, [
                'image_url'        => $this->mediaHost->publicJpegUrl($path),
                'is_carousel_item' => 'true',
            ], $token, sprintf('media (carousel item %d/%d)', $i + 1, count($paths)));

            $this->pollUntilFinished($childId, $token);
            $childIds[] = $childId;
        }

        return $this->createContainer($igUserId, [
            'media_type' => 'CAROUSEL',
            'children'   => implode(',', $childIds),
            'caption'    => $caption,
        ], $token, 'media (create carousel container)');
    }

    /** @param array<string, string> $body поля контейнера помимо access_token */
    private function createContainer(string $igUserId, array $body, string $token, string $step): string
    {
        $response = $this->httpClient->request('POST', self::API_BASE . "/{$igUserId}/media", [
            'body'    => $body + ['access_token' => $token],
            'timeout' => 60,
        ]);

        $data = $response->toArray(false);
        $this->assertNoError($data, $step);

        $creationId = $data['id'] ?? null;
        if ($creationId === null) {
            throw new \RuntimeException('IG media create не вернул id: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return (string) $creationId;
    }

    private function pollUntilFinished(string $creationId, string $token, int $maxAttempts = self::POLL_MAX_ATTEMPTS): void
    {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $response = $this->httpClient->request('GET', self::API_BASE . "/{$creationId}", [
                'query'   => [
                    'fields'       => 'status_code,status',
                    'access_token' => $token,
                ],
                'timeout' => 30,
            ]);

            $data = $response->toArray(false);
            $this->assertNoError($data, 'media status poll');

            $status = $data['status_code'] ?? null;
            if ($status === 'FINISHED') {
                return;
            }
            if ($status === 'ERROR' || $status === 'EXPIRED') {
                $detail = str_replace($token, '[redacted]', (string) ($data['status'] ?? ''));
                $reason = $detail !== '' && $detail !== $status ? ' — ' . mb_substr($detail, 0, 400) : '';
                throw new \RuntimeException("IG media контейнер {$creationId}: {$status}{$reason}");
            }
            if ($status !== 'IN_PROGRESS') {
                throw new \RuntimeException('IG media поллинг вернул неожиданный статус: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
            }

            sleep(self::POLL_SLEEP_SEC);
        }

        throw new \RuntimeException("IG media контейнер {$creationId} не готов после {$maxAttempts} попыток поллинга.");
    }

    private function publishContainer(string $igUserId, string $creationId, string $token): string
    {
        $response = $this->httpClient->request('POST', self::API_BASE . "/{$igUserId}/media_publish", [
            'body'    => [
                'creation_id'  => $creationId,
                'access_token' => $token,
            ],
            'timeout' => 60,
        ]);

        $data = $response->toArray(false);
        $this->assertNoError($data, 'media_publish');

        $publishedId = $data['id'] ?? null;
        if ($publishedId === null) {
            throw new \RuntimeException('IG media_publish не вернул id: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return (string) $publishedId;
    }

    /** @param array<string, mixed> $data */
    private function assertNoError(array $data, string $step): void
    {
        if (!isset($data['error'])) {
            return;
        }

        $message = $data['error']['message'] ?? 'unknown';
        $code = $data['error']['code'] ?? null;
        $suffix = $code !== null ? " (code {$code})" : '';

        throw new \RuntimeException("IG {$step} error: {$message}{$suffix}");
    }
}
