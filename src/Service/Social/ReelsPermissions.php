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

    public function blockers(Brand $brand, int $galleryCount): array
    {
        $grant = $this->current($brand);

        return ModerationPolicy::promotionBlockers($brand->isPublished(), $grant ? count($grant->materials) : $galleryCount, $grant !== null);
    }
}
