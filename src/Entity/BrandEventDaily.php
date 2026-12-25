<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_brand_day_event', columns: ['brand_id', 'day', 'event_type'])]
#[ORM\Index(name: 'idx_event_start', columns: ['event_type', 'day'])]
final class BrandEventDaily
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Brand $brand;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $day;

    #[ORM\Column(length: 24)]
    private string $eventType;

    #[ORM\Column]
    private int $cnt;
}
