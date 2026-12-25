<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_reels_consent', columns: ['brand_id', 'id'])]
class ReelsConsent
{
    public const TEXT = 'Подтверждаю права на выбранные фотографии и разрешаю WEARBASE использовать их для подготовки и публикации ролика в Instagram. До публикации разрешение можно отозвать здесь.';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function getId(): ?int { return $this->id; }

    #[ORM\Column(type: 'text')]
    public readonly string $wording;

    #[ORM\Column(length: 64)]
    public readonly string $version;

    #[ORM\Column(length: 100, unique: true, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $externalUrl = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $insights = null;

    public function __construct(
        #[ORM\Column] public readonly int $brandId,
        #[ORM\Column] public readonly int $userId,
        #[ORM\Column(length: 12)] public readonly string $decision,
        #[ORM\Column(type: 'json')] public readonly array $materials,
        #[ORM\Column] public readonly \DateTimeImmutable $createdAt,
    ) {
        $this->wording = self::TEXT;
        $this->version = hash('sha256', $this->wording);
    }
}
