<?php

declare(strict_types=1);

namespace App\Service\Social;

use App\Entity\Brand;
use App\Entity\BrandImage;
use App\Entity\ProductImage;
use App\Entity\ReelsConsent;
use App\Entity\User;
use App\Repository\BrandUserRepository;
use App\Service\Moderation\ModerationPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Vich\UploaderBundle\Storage\StorageInterface;

final readonly class ReelsPermissions
{
    public function __construct(
        private EntityManagerInterface $em,
        private BrandUserRepository $members,
        private StorageInterface $storage,
        private ClockInterface $clock,
        #[Autowire('%kernel.project_dir%/public_html')] private string $public,
    ) {}

    /** @return array<string, string> Ключ фиксирует источник, запись и содержимое файла. */
    public function choices(Brand $brand, ?array $keys = null): array
    {
        $choices = [];
        $seen = [];
        foreach ($this->images($brand, $keys) as $image) {
            if ($image->getStatus() !== Statuses::Active) {
                continue;
            }
            $type = $image instanceof BrandImage ? 'brands' : 'products';
            $field = $image->getImage() ? 'imageFile' : 'previewFile';
            $name = $image->getImage() ?: $image->getPreview();
            if (!$name || basename($name) !== $name) {
                continue;
            }
            $uri = '/images/'.$type.'/'.$name;
            if (!is_file($this->public.$uri)) {
                $uri = $this->storage->resolveUri($image, $field);
            }
            $file = $uri ? realpath($this->public.$uri) : false;
            if (!$file || !str_starts_with($file, realpath($this->public.'/images/'.$type).'/')
                || !is_file($file) || !is_readable($file) || !@getimagesize($file)) {
                continue;
            }
            $hash = hash_file('sha256', $file);
            if ($hash && !isset($seen[$hash])) {
                $choices[$image->materialKey().':'.$hash] = $uri;
                $seen[$hash] = true;
            }
        }

        return $choices;
    }

    private function images(Brand $brand, ?array $keys): iterable
    {
        if ($keys !== null) {
            foreach ($keys as $key) {
                [$type, $id] = explode(':', $key, 3);
                $image = $this->em->find($type === 'brand' ? BrandImage::class : ProductImage::class, (int) $id);
                $owner = $image instanceof BrandImage ? $image->getBrand() : $image?->getProduct()?->getBrand();
                if ($owner === $brand) {
                    yield $image;
                }
            }
            return;
        }
        yield from $brand->getImages();
        foreach ($brand->getProducts() as $product) {
            yield from $product->getProductImages();
        }
    }

    public function record(Brand $brand, User $actor, string $decision, array $keys, bool $confirmed): void
    {
        $selected = [];
        if ($decision === 'grant') {
            if (!$confirmed || count($keys) < BrandGalleryImages::MIN_SLIDES || count($keys) > BrandGalleryImages::MAX_SLIDES
                || array_filter($keys, static fn ($key) => !is_string($key) || !preg_match('/^(brand|product):\d+:[a-f0-9]{64}$/D', $key))) {
                throw new \DomainException('Проверьте количество фотографий и подтвердите разрешение.');
            }
            $selected = $this->choices($brand, $keys);
            if (array_keys($selected) !== $keys) {
                throw new \DomainException('Нужны разные доступные фотографии вашего бренда. Обновите страницу.');
            }
        } elseif (!in_array($decision, ['decline', 'revoke'], true)) {
            throw new \DomainException('Выберите действие.');
        }
        $this->em->persist(new ReelsConsent($brand->getId(), $actor->getId(), $decision, $selected, $this->clock->now()));
        $this->em->flush();
    }

    public function current(Brand $brand): ?ReelsConsent
    {
        $row = $this->em->getRepository(ReelsConsent::class)->findOneBy(['brandId' => $brand->getId()], ['id' => 'DESC']);
        if ($row?->decision !== 'grant' || $row->wording !== ReelsConsent::TEXT) {
            return null;
        }
        $owner = $this->members->findOneBy(['brand' => $brand, 'user' => $row->userId]);
        if (!$this->members->canManage($owner) || !$owner->getUser()->isEmailVerified()
            || $this->choices($brand, array_keys($row->materials)) !== $row->materials) {
            return null;
        }

        return $row;
    }

    public function saveResult(array $data): bool
    {
        $id = $data['external_id'] ?? '';
        $url = $data['url'] ?? '';
        if (!is_string($id) || !preg_match('/^\d{1,100}$/D', $id) || !is_string($url) || strlen($url) > 512
            || !preg_match('~^https://(?:www\.)?instagram\.com/(?:reel|p)/[a-zA-Z0-9_-]+/?$~D', $url)
            || !is_array($data['metrics'] ?? null)) {
            return false;
        }
        $db = $this->em->getConnection();
        $params = [$data['consent_id'] ?? 0, $data['prod_id'] ?? 0, $id];
        $where = "id=? AND brand_id=? AND decision='grant' AND (external_id IS NULL OR external_id=?)";
        $metrics = array_filter(array_intersect_key($data['metrics'], array_flip(['reach', 'views', 'likes', 'comments', 'shares', 'saved'])), 'is_int');
        $json = $metrics ? json_encode($metrics, JSON_THROW_ON_ERROR) : null;
        $db->executeStatement("UPDATE reels_consent SET external_id=?, external_url=?, insights=COALESCE(?,insights) WHERE $where",
            [$id, $url, $json, ...$params]);

        return (bool) $db->fetchOne("SELECT 1 FROM reels_consent WHERE $where AND external_id IS NOT NULL", $params);
    }

    public function published(Brand $brand): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT external_url, insights FROM reels_consent WHERE brand_id=? AND external_id IS NOT NULL ORDER BY id DESC',
            [$brand->getId()],
        );
        foreach ($rows as &$row) {
            $row['insights'] = json_decode($row['insights'] ?? '{}', true);
        }

        return $rows;
    }

    public function blockers(Brand $brand, int $galleryCount): array
    {
        $grant = $this->current($brand);

        return ModerationPolicy::promotionBlockers($brand->isPublished(), $grant ? count($grant->materials) : $galleryCount, $grant !== null);
    }
}
