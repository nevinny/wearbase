<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\BrandClaim;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Service\Moderation\ApplicationMatcher;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BrandUser>
 */
class BrandUserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BrandUser::class);
    }

    public function canManage(?BrandUser $membership, bool $allowManager = false): bool
    {
        if (!$membership?->isAccepted()) {
            return false;
        }
        if ($membership->isOwner()) {
            return $this->ownerAuthority($membership) !== null;
        }

        return $allowManager && $membership->getRole() === BrandUser::ROLE_MANAGER
            && $this->hasAuthorizedInviter($membership, []);
    }

    private function hasAuthorizedInviter(BrandUser $membership, array $seen): bool
    {
        $inviter = $membership->getInvitedBy();
        if (!$inviter || isset($seen[$inviter->getId()])) {
            return false;
        }
        $seen[$inviter->getId()] = true;
        $owner = $this->findOneBy(['brand' => $membership->getBrand(), 'user' => $inviter]);

        return $owner && $this->ownerAuthority($owner, $seen) !== null;
    }

    public function ownerAuthority(BrandUser $membership, array $seen = []): ?string
    {
        if (!$membership->isAcceptedOwner()) {
            return null;
        }
        $brand = $membership->getBrand();
        $user = $membership->getUser();
        $em = $this->getEntityManager();
        $claim = $em->getRepository(BrandClaim::class)->findOneBy([
            'user' => $user, 'brand' => $brand, 'status' => BrandClaim::STATUS_APPROVED,
        ], ['id' => 'DESC']);
        if ($claim?->getReviewedAt() && $claim->getVerifiedVia()) {
            return $claim->getVerifiedVia();
        }
        $review = $em->getRepository(BrandModeration::class)->findOneByBrand($brand);
        if ($review?->getSource() !== BrandModeration::SOURCE_SELF_REGISTER) {
            return 'existing_owner';
        }
        if ($this->hasAuthorizedInviter($membership, $seen)) {
            return 'owner_invitation';
        }
        if ($review->getControlProof() !== 'confirmed' || $review->getIdentityMatch() !== 'confirmed') {
            return null;
        }
        $checked = array_column($review->getEvidence() ?? [], 'url');
        foreach ($brand->getLinks() as $link) {
            if (!$link->isPublished() || $link->getLinkType() !== 'website') {
                continue;
            }
            $host = parse_url((string) $link->getLinkUrl(), PHP_URL_HOST);
            if (!$host || !ApplicationMatcher::controlsDomain($user->getEmail(), $user->isEmailVerified(), $host)) {
                continue;
            }
            foreach ($checked as $url) {
                if (ApplicationMatcher::controlsDomain($user->getEmail(), $user->isEmailVerified(), parse_url($url, PHP_URL_HOST) ?: null)) {
                    return 'verified_domain';
                }
            }
        }

        return null;
    }
}
