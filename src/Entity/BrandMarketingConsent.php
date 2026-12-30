<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Отдельный цикл подтверждения подписки, без создания заявки на отчёт или прав на бренд. */
#[ORM\Entity]
#[ORM\Table(name: 'brand_marketing_consent')]
#[ORM\Index(name: 'idx_brand_marketing_email', columns: ['email'])]
class BrandMarketingConsent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $email;

    #[ORM\Column(length: 32)]
    private string $source;

    #[ORM\Column(type: Types::TEXT)]
    private string $consentText;

    #[ORM\Column]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verificationSentAt = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $confirmationHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $unsubscribeToken = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $unsubscribedAt = null;
}
