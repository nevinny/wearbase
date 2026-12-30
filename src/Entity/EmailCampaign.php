<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'email_campaign')]
class EmailCampaign
{
    #[ORM\Id, ORM\Column(length: 48)]
    private string $code;
}
