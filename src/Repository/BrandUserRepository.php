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

    public function ownerAuthority(BrandUser $membership): ?string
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
