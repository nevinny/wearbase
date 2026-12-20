<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Закрытая очередь. Запрос сам по себе не подтверждает право на получение отчёта. */
#[ORM\Entity]
#[ORM\Table(name: 'brand_report_request')]
#[ORM\UniqueConstraint(name: 'uniq_report_brand_email_day', columns: ['brand_id', 'email', 'request_day'])]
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
}
