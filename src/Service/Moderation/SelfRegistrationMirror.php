<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Brand;
use App\Entity\BrandRagPipeline;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;

final readonly class SelfRegistrationMirror
{
    public const SLUG_CONFLICT = 'адрес занят другой карточкой';

    public function __construct(private EntityManagerInterface $em) {}

    /** Продовый ID стабилен при переименовании. Совпадение slug не доказывает тождество. */
    public function sync(array $item, bool $dryRun = false, ?string &$conflict = null): ?Brand
    {
        $conflict = null;
        $id = (int) ($item['prod_id'] ?? $item['brand_id'] ?? 0);
        $slug = trim((string) ($item['slug'] ?? ''));
        if ($id <= 0 || $slug === '' || empty($item['title']) || !empty($item['merged_into_id']) || !empty($item['closed_at'])
            || !in_array($item['status'] ?? null, ['new', 'active'], true)) {
            $conflict = 'недоступная исходная карточка';
            return null;
        }
        $repo = $this->em->getRepository(Brand::class);
        $brand = $repo->findOneBy(['mirrorProdId' => $id]);
        if ($brand?->isMerged() || $brand?->isClosed()
            || in_array($brand?->getStatus(), [Statuses::Deleted, Statuses::System], true)) {
            $conflict = 'локальная карточка недоступна';
            return null;
        }
        $collision = $repo->findOneBy(['slug' => $slug]);
        if ($collision && $collision !== $brand) {
            $conflict = self::SLUG_CONFLICT;
            return null;
        }
        if ($dryRun) {
            return $brand;
        }

        return $this->em->wrapInTransaction(function () use ($brand, $item, $slug, $id): Brand {
            if (!$brand) {
                $brand = (new Brand())->setMirrorProdId($id)->setStatus(Statuses::New);
                $this->em->persist($brand);
                $this->em->persist((new BrandRagPipeline())->setBrand($brand));
            } elseif (!$this->em->getRepository(BrandRagPipeline::class)->findOneBy(['brand' => $brand])) {
                $this->em->persist((new BrandRagPipeline())->setBrand($brand));
            }
            $brand->setSlug($slug)->setPublishPending(false);
            if (!$brand->matchesTitleIgnoringCase($item['title'])) {
                $brand->setTitle($item['title']);
            }
            foreach (['city', 'description', 'anons', 'founding_year'] as $field) {
                if (array_key_exists($field, $item)) {
                    $method = $field === 'founding_year' ? 'setFoundingYear' : 'set'.ucfirst($field);
                    $brand->$method($item[$field]);
                }
            }

            return $brand;
        });
    }
}
