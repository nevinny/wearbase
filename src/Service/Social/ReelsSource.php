<?php

declare(strict_types=1);

namespace App\Service\Social;

use App\Entity\SocialPost;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ReelsSource
{
    public function __construct(
        private HttpClientInterface $http,
        #[Autowire('%env(default::PROD_API_URL)%')] private ?string $url,
        #[Autowire('%env(default::AGENT_API_TOKEN)%')] private ?string $token,
        #[Autowire('%kernel.project_dir%/public_html')] private string $public,
        #[Autowire('%env(default::AGENT_API_SECRET)%')] private ?string $secret = null,
    ) {}

    public function available(): array
    {
        if (!$this->url || !$this->token) {
            throw new \RuntimeException('Нет подключения к API разрешений.');
        }

        return $this->http->request('GET', rtrim($this->url, '/').'/api/v1/brands/reels', [
            'headers' => ['X-Agent-Token' => $this->token], 'max_redirects' => 0,
        ])->toArray()['items'];
    }

    public function allowed(SocialPost $post, ?array $items = null): bool
    {
        $brand = $post->getBrand();
        if (!$brand?->getMirrorProdId() || !$post->getReelsConsentId()) {
            return false;
        }
        foreach ($items ?? $this->available() as $item) {
            if ($item['prod_id'] === $brand->getMirrorProdId()
                && $item['consent_id'] === $post->getReelsConsentId()
                && $item['slug'] === $brand->getSlug()
                && $brand->matchesTitleIgnoringCase($item['title'])) {
                return true;
            }
        }

        return false;
    }

    public function reviewValid(SocialPost $post): bool
    {
        return $post->getReelsReview() && $post->getMediaType() === SocialPost::MEDIA_REELS
            && $post->getReelsReview()['digest'] === $this->digest($post) && $this->allowed($post);
    }

    public function report(SocialPost $post, array $metrics): void
    {
        if (!$this->secret || !$this->token || !$this->url || !$post->getExternalId() || !$post->getExternalUrl()) {
            throw new \RuntimeException('Для обратной связи нужны доступ к API и подтверждённая ссылка.');
        }
        $body = json_encode(['prod_id' => $post->getBrand()->getMirrorProdId(), 'consent_id' => $post->getReelsConsentId(),
            'external_id' => $post->getExternalId(), 'url' => $post->getExternalUrl(), 'metrics' => $metrics], JSON_THROW_ON_ERROR);
        $response = $this->http->request('POST', rtrim($this->url, '/').'/api/v1/brands/reels/result', [
            'headers' => ['X-Agent-Token' => $this->token, 'X-Signature' => hash_hmac('sha256', $body, $this->secret),
                'Content-Type' => 'application/json'], 'body' => $body, 'max_redirects' => 0,
        ])->toArray();
        if (!($response['ok'] ?? false)) {
            throw new \RuntimeException('Прод не принял результат публикации.');
        }
    }

    public function materialize(array $item): array
    {
        $paths = [];
        foreach ($item['materials'] as $key => $uri) {
            $digest = substr($key, strrpos($key, ':') + 1);
            if (!preg_match('/^[a-f0-9]{64}$/D', $digest) || !preg_match('~^/images/(brands|products)/~', $uri)
                || str_contains($uri, '..')) {
                throw new \RuntimeException('Некорректный материал');
            }
            $bytes = $this->http->request('GET', rtrim($this->url, '/').$uri, ['max_redirects' => 0])->getContent();
            if (hash('sha256', $bytes) !== $digest || !@getimagesizefromstring($bytes)) {
                throw new \RuntimeException('Содержимое кадра изменилось');
            }
            $path = '/images/social/sources/'.$digest.'.img';
            $dir = dirname($this->public.$path);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('Нет каталога для исходников');
            }
            if (file_put_contents($this->public.$path, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw new \RuntimeException('Не удалось сохранить кадр');
            }
            $paths[] = $path;
        }

        return $paths;
    }

    public function digest(SocialPost $post): string
    {
        $data = [$post->getReelsConsentId(), $post->getBrand()?->getMirrorProdId(), $post->getChannel()?->getId(),
            $post->getCaption(), $post->getScriptJson()];
        foreach ([$post->getMediaPath(), $post->getCoverPath()] as $path) {
            if (!$path || !is_file($this->public.$path) || !filesize($this->public.$path)) {
                throw new \RuntimeException('Нет видео или обложки');
            }
            $data[] = hash_file('sha256', $this->public.$path);
        }

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
