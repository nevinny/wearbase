<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'campaign_account_event')]
#[ORM\UniqueConstraint(name: 'account_first_event', columns: ['campaign_code', 'user_id', 'kind'])]
class CampaignAccountEvent
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private int $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 48)]
    private string $campaignCode;

    #[ORM\Column(length: 12)]
    private string $segment;

    #[ORM\Column(length: 32)]
    private string $kind;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;
}
