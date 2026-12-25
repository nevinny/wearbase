<?php

namespace App\Entity;

use App\Repository\BrandLinkRepository;
use Doctrine\ORM\Mapping as ORM;
use Nevinny\AdminCoreBundle\Entity\Trait\Created;
use Nevinny\AdminCoreBundle\Entity\Trait\DefaultFields;
use Nevinny\AdminCoreBundle\Entity\Trait\Owner;
use Nevinny\AdminCoreBundle\Entity\Trait\Status;

#[ORM\Entity(repositoryClass: BrandLinkRepository::class)]
class BrandLink
{
    use DefaultFields, Created, Owner, Status;

    public const MAX_LINKS_PER_BRAND = 8;

    /** Дубль по нормализованному URL среди активных ссылок бренда (кроме самой редактируемой). */
    public function duplicatesActiveLink(Brand $brand): bool
    {
        $normalized = mb_strtolower(rtrim((string) $this->getLinkUrl(), '/'));
        foreach ($brand->getActiveLinks() as $existing) {
            if ($existing->getId() === $this->getId()) {
                continue;
            }
            if (mb_strtolower(rtrim((string) $existing->getLinkUrl(), '/')) === $normalized) {
                return true;
            }
        }

        return false;
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $linkUrl = null;

    /**
     * Тип ссылки: 'website' | 'instagram' | 'vk' | 'telegram' | 'youtube' | 'tiktok' | 'other'
     */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $linkType = null;

    #[ORM\ManyToOne(inversedBy: 'links')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Brand $brand = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLinkUrl(): ?string
    {
        return $this->linkUrl;
    }

    public function setLinkUrl(?string $linkUrl): static
    {
        $this->linkUrl = $linkUrl;

        return $this;
    }

    public function getLinkType(): ?string
    {
        return $this->linkType;
    }

    public function setLinkType(?string $linkType): static
    {
        $this->linkType = $linkType;

        return $this;
    }

    public function getBrand(): ?Brand
    {
        return $this->brand;
    }

    public function setBrand(?Brand $brand): static
    {
        $this->brand = $brand;

        return $this;
    }
}
