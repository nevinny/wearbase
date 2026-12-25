<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Brand;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Entity\Product;
use App\Entity\User;
use App\Service\Moderation\ModerationPolicy;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Clock\ClockInterface;

#[AsDoctrineListener(Events::postPersist)]
#[AsDoctrineListener(Events::postUpdate)]
final readonly class IntakeMilestoneListener
{
    public function __construct(private ClockInterface $clock) {}

    public function postPersist(PostPersistEventArgs $event): void
    {
        $this->record($event);
    }

    public function postUpdate(PostUpdateEventArgs $event): void
    {
        $this->record($event);
    }

    private function record(PostPersistEventArgs|PostUpdateEventArgs $event): void
    {
        $entity = $event->getObject();
        $em = $event->getObjectManager();
        $db = $em->getConnection();
        if ($entity instanceof User && $entity->getEmailVerifiedAt()
            && isset($em->getUnitOfWork()->getEntityChangeSet($entity)['emailVerifiedAt'])) {
            $db->executeStatement("UPDATE brand_moderation SET first_verified_at=?
                WHERE observed=1 AND source='self_register' AND first_verified_at IS NULL
                AND brand_id IN (SELECT brand_id FROM brand_user WHERE user_id=? AND role='owner' AND accepted_at IS NOT NULL)",
                [$entity->getEmailVerifiedAt()->format('Y-m-d H:i:s'), $entity->getId()]);
            return;
        }
        if ($entity instanceof Product && $event instanceof PostPersistEventArgs) {
            $db->executeStatement("UPDATE brand_moderation SET first_product_at=?
                WHERE observed=1 AND source='self_register' AND first_product_at IS NULL AND brand_id=?",
                [$this->clock->now()->format('Y-m-d H:i:s'), $entity->getBrand()?->getId()]);
            return;
        }
        $brand = match (true) {
            $entity instanceof Brand => $entity,
            $entity instanceof BrandLink, $entity instanceof BrandModeration => $entity->getBrand(),
            default => null,
        };
        if (!$brand || !$db->fetchOne("SELECT 1 FROM brand_moderation WHERE brand_id=? AND observed=1
            AND source='self_register' AND first_ready_at IS NULL", [$brand->getId()])) {
            return;
        }
        $review = $em->getRepository(BrandModeration::class)->findOneByBrand($brand);
        if (ModerationPolicy::forBrand($brand, $review) === []) {
            $db->executeStatement('UPDATE brand_moderation SET first_ready_at=? WHERE brand_id=? AND first_ready_at IS NULL',
                [$this->clock->now()->format('Y-m-d H:i:s'), $brand->getId()]);
        }
    }
}
