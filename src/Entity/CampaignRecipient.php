<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'campaign_recipient')]
#[ORM\UniqueConstraint(name: 'campaign_user', columns: ['campaign_id', 'user_id'])]
#[ORM\UniqueConstraint(name: 'campaign_email', columns: ['campaign_id', 'email_hash'])]
class CampaignRecipient
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private int $id;

    #[ORM\ManyToOne(targetEntity: EmailCampaign::class)]
    #[ORM\JoinColumn(name: 'campaign_id', referencedColumnName: 'code', nullable: false)]
    private EmailCampaign $campaign;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 64)]
    private string $emailHash;

    #[ORM\Column(length: 12)]
    private string $segment;

    #[ORM\Column(length: 32, unique: true)]
    private string $token;

    #[ORM\Column(length: 32, unique: true)]
    private string $botToken;

    #[ORM\Column(length: 128, unique: true, nullable: true)]
    private ?string $taskId = null;

    #[ORM\Column]
    private \DateTimeImmutable $reservedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $telegramHash = null;
}
