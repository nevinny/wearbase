<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Brand;
use App\Entity\BrandImage;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Entity\BrandStore;
use App\Entity\BrandUser;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Entity\User;
use App\Service\Moderation\OnboardingSignal;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

#[AsDoctrineListener(Events::onFlush)]
final readonly class OnboardingListener
{
    public function __construct(private TokenStorageInterface $tokens, private OnboardingSignal $signal) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof User || !$user->getId()) {
            return;
        }
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $brands = [];
        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()] as $entity) {
            $brand = match (true) {
                $entity instanceof Brand => $entity,
                $entity instanceof BrandLink, $entity instanceof BrandImage,
                $entity instanceof Product, $entity instanceof BrandStore => $entity->getBrand() ?? ($uow->getOriginalEntityData($entity)['brand'] ?? null),
                $entity instanceof ProductVariant => $entity->getProduct()?->getBrand(),
                default => null,
            };
            if ($brand?->getId()) {
                $brands[$brand->getId()] = $brand;
            }
        }
        foreach ($brands as $brand) {
            $member = $em->getRepository(BrandUser::class)->findOneBy(['brand' => $brand, 'user' => $user]);
            if (!$member?->isAccepted()) {
                continue;
            }
            $review = $em->getRepository(BrandModeration::class)->findOneByBrand($brand);
            if ($review) {
                $this->signal->touch($review);
                $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(BrandModeration::class), $review);
            }
        }
    }
}
