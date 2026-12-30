<?php

declare(strict_types=1);

namespace App\Service\Campaign;

use App\Entity\User;
use App\Repository\BrandOutreachRepository;
use App\Repository\NewsletterSubscriberRepository;
use App\Service\BrandMarketing;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class NewYearAudience
{
    public function __construct(
        private EntityManagerInterface $em,
        private Connection $db,
        private BrandMarketing $marketing,
        private NewsletterSubscriberRepository $newsletter,
        private BrandOutreachRepository $outreach,
    ) {}

    /** @return \Generator<int, array{User, string, string}> */
    public function recipients(): \Generator
    {
        $seen = [];
        $users = $this->em->createQuery('SELECT u FROM App\Entity\User u WHERE u.status = :active AND u.emailVerifiedAt IS NOT NULL ORDER BY u.id')
            ->setParameter('active', 'active')->getResult();
        foreach ($users as $user) {
            $email = strtolower(trim((string) $user->getEmail()));
            if (isset($seen[$email]) || $user->isManaged() || $user->getFamilyRole() === User::FAMILY_ROLE_CHILD
                || !filter_var($email, FILTER_VALIDATE_EMAIL) || str_ends_with($email, '@'.User::MANAGED_EMAIL_DOMAIN)) {
                continue;
            }

            $owner = NewYearGifts::isOwner($user);
            if ($owner) {
                $optOut = $this->marketing->advertisingToken($email);
            } else {
                $subscriber = $this->newsletter->findOneBy(['email' => $email]);
                $optOut = $subscriber?->isActive() && !$this->outreach->isSuppressed($email)
                    ? $subscriber->getUnsubscribeToken() : null;
            }
            if (!$optOut || $this->db->fetchOne(
                'SELECT 1 FROM campaign_recipient WHERE campaign_id = ? AND (user_id = ? OR email_hash = ?)',
                [NewYearTracking::CODE, $user->getId(), hash('sha256', $email)],
            )) {
                continue;
            }
            $seen[$email] = true;
            yield [$user, $owner ? 'brand' : 'customer', $optOut];
        }
    }
}
