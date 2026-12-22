<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Этап переписки не меняет ни модерацию, ни права на карточку. */
trait BrandIntakeTracking
{
    #[ORM\Column(length: 16, options: ['default' => 'new'])]
    private string $intakeStage = 'new';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $intakeNote = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $intakeUpdatedAt = null;
}
