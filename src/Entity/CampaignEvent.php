<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'campaign_event')]
#[ORM\UniqueConstraint(name: 'campaign_first_event', columns: ['recipient_id', 'kind'])]
class CampaignEvent
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private int $id;

    #[ORM\ManyToOne(targetEntity: CampaignRecipient::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CampaignRecipient $recipient;

    #[ORM\Column(length: 32)]
    private string $kind;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;
}
