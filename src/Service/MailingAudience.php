<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\BrandUser;
use App\Entity\User;
use App\Repository\BrandOutreachRepository;
use App\Repository\NewsletterSubscriberRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;

final readonly class MailingAudience
{
    public function __construct(
        private EntityManagerInterface $em,
        private BrandMarketing $marketing,
        private NewsletterSubscriberRepository $newsletter,
        private BrandOutreachRepository $outreach,
    ) {}

    public static function isOwner(User $user): bool
    {
        return $user->getBrandUsers()->exists(static fn ($key, BrandUser $member) => self::isEligibleOwnership($member));
    }

    public static function isEligibleOwnership(BrandUser $member): bool
    {
        $brand = $member->getBrand();

        return $member->isAcceptedOwner() && !$brand->isMerged() && !$brand->isClosed()
            && !in_array($brand->getStatus(), [Statuses::Deleted, Statuses::System], true);
    }

    public static function eligibleProfile(User $user): bool
    {
        $email = mb_strtolower(trim((string) $user->getEmail()));

        return $user->getStatus() === 'active' && !$user->isManaged() && $user->getFamilyRole() !== User::FAMILY_ROLE_CHILD
            && filter_var($email, FILTER_VALIDATE_EMAIL) && !str_ends_with($email, '@'.User::MANAGED_EMAIL_DOMAIN);
    }

    /** @return \Generator<int, array{User, string, string}> */
    public function eligible(): \Generator
    {
        $seen = [];
        $users = $this->em->createQuery('SELECT u FROM App\Entity\User u WHERE u.status = :active AND u.emailVerifiedAt IS NOT NULL ORDER BY u.id')
            ->setParameter('active', 'active')->getResult();
        foreach ($users as $user) {
            $email = strtolower(trim((string) $user->getEmail()));
            if (isset($seen[$email]) || !self::eligibleProfile($user)) {
                continue;
            }

            $owner = self::isOwner($user);
            if ($owner) {
                $optOut = $this->marketing->advertisingToken($email);
            } else {
                $subscriber = $this->newsletter->findOneBy(['email' => $email]);
                $optOut = $subscriber?->isActive() && !$this->outreach->isSuppressed($email)
                    ? $subscriber->getUnsubscribeToken() : null;
            }
            if (!$optOut) {
                continue;
            }
            $seen[$email] = true;
            yield [$user, $owner ? 'brand' : 'customer', $optOut];
        }
    }
}
