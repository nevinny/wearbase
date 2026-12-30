<?php

declare(strict_types=1);

namespace App\Service\Campaign;

use App\Entity\User;
use App\Service\MailingAudience;
use Doctrine\DBAL\Connection;

final readonly class NewYearAudience
{
    public function __construct(private MailingAudience $audience, private Connection $db) {}

    /** @return \Generator<int, array{User, string, string}> */
    public function recipients(): \Generator
    {
        foreach ($this->audience->eligible() as [$user, $segment, $optOut]) {
            if (!$this->db->fetchOne(
                'SELECT 1 FROM campaign_recipient WHERE campaign_id = ? AND (user_id = ? OR email_hash = ?)',
                [NewYearTracking::CODE, $user->getId(), hash('sha256', strtolower(trim($user->getEmail())))],
            )) {
                yield [$user, $segment, $optOut];
            }
        }
    }
}
