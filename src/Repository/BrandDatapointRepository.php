<?php

namespace App\Repository;

use App\Entity\Brand;
use App\Entity\BrandDatapoint;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BrandDatapoint>
 */
class BrandDatapointRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BrandDatapoint::class);
    }

    public function markOwnerLink(\App\Entity\BrandLink $link): void
    {
        foreach (BrandDatapoint::FIELDS[BrandDatapoint::TYPE_LINK] as $field) {
            $this->markOwner($link->getBrand(), BrandDatapoint::TYPE_LINK, $link->getId(), $field);
        }
    }

    public function markOwnerField(Brand $brand, string $field): void
    {
        $type = in_array($field, BrandDatapoint::FIELDS[BrandDatapoint::TYPE_CONTACT], true)
            ? BrandDatapoint::TYPE_CONTACT : BrandDatapoint::TYPE_PROFILE;
        $this->markOwner($brand, $type, null, $field);
    }

    private function markOwner(Brand $brand, string $type, ?int $targetId, string $field): void
    {
        $this->getOrCreate($brand, $type, $targetId, $field)
                ->setProvenance(BrandDatapoint::PROV_OWNER)
                ->setOwnerEditedAt(new \DateTime())
                ->setState(BrandDatapoint::STATE_ACTIVE)
                ->setConfirmCount(0)->setRejectCount(0)->setRejectWindow(0)
                ->setQueuedRevalidateAt(null);
    }

    /** Ленивое создание: строки нет = enrichment/active по умолчанию. */
    public function getOrCreate(Brand $brand, string $targetType, ?int $targetId, string $field): BrandDatapoint
    {
        $dp = $this->findOneBy([
            'brand'      => $brand,
            'targetType' => $targetType,
            'targetId'   => $targetId,
            'field'      => $field,
        ]);

        if ($dp === null) {
            $dp = (new BrandDatapoint())
                ->setBrand($brand)
                ->setTargetType($targetType)
                ->setTargetId($targetId)
                ->setField($field);
            $this->getEntityManager()->persist($dp);
        }

        return $dp;
    }

    /**
     * Скрытые точки бренда — для фильтрации на странице.
     * @return BrandDatapoint[]
     */
    public function findHiddenByBrand(Brand $brand): array
    {
        return $this->findBy(['brand' => $brand, 'state' => BrandDatapoint::STATE_HIDDEN]);
    }

    /**
     * Очередь ре-обогащения для агента (GET /api/v1/revalidation-queue).
     * @return BrandDatapoint[]
     */
    public function findQueuedForRevalidation(int $limit = 100): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.queuedRevalidateAt IS NOT NULL')
            ->andWhere('d.revalidatedAt IS NULL')
            ->orderBy('d.queuedRevalidateAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** Точка с provenance=owner? (owner-guard в BrandIngestService) */
    public function isOwnerProvenance(Brand $brand, string $targetType, ?int $targetId, string $field): bool
    {
        return $brand->getId() !== null && $this->count([
            'brand'      => $brand,
            'targetType' => $targetType,
            'targetId'   => $targetId,
            'field'      => $field,
            'provenance' => BrandDatapoint::PROV_OWNER,
        ]) > 0;
    }
}
