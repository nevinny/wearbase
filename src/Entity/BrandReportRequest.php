<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Закрытая очередь. Запрос сам по себе не подтверждает право на получение отчёта. */
#[ORM\Entity]
#[ORM\Table(name: 'brand_report_request')]
#[ORM\UniqueConstraint(name: 'uniq_report_brand_email_day', columns: ['brand_id', 'email', 'request_day'])]
#[ORM\UniqueConstraint(name: 'uniq_publication_member', columns: ['publication_member_id', 'email'])]
class BrandReportRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Brand $brand;

    #[ORM\Column(length: 254)]
    private string $email;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $requestDay;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private bool $placementRequested;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $confirmationHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmationSentAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $confirmationExpiresAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reportSentAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $publicationMemberId = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publicationRequestedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publicationSentAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $recurringSentAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $recurringRequested = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $recurringConfirmedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $recurringUnsubscribedAt = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $recurringToken = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $marketingRequested = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $marketingConsent = null;

    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $unsubscribeToken = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $unsubscribedAt = null;
}
