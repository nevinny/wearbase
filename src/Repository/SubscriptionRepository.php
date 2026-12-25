<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Brand;
use App\Entity\Subscription;
use App\Entity\Tariff;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Subscription>
 */
class SubscriptionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Subscription::class);
    }

    private function activeQuery(\DateTimeImmutable $now): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.currentPeriodStart <= :now AND s.currentPeriodEnd > :now')
            ->andWhere('s.status = :active OR (s.status = :trial AND (s.trialEndsAt IS NULL OR s.trialEndsAt > :now))')
            ->setParameter('active', Subscription::STATUS_ACTIVE)
            ->setParameter('trial', Subscription::STATUS_TRIAL)
            ->setParameter('now', $now);
    }

    public function findActiveByBrand(Brand $brand, ?\DateTimeImmutable $now = null): ?Subscription
    {
        return $this->activeQuery($now ?? new \DateTimeImmutable())
            ->andWhere('s.brand = :brand')
            ->setParameter('brand', $brand)
            ->orderBy('s.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Free сохраняет базовые лимиты после trial. Не возобновляем отменённую или платную подписку. */
    public function findForCabinet(Brand $brand): ?Subscription
    {
        if ($active = $this->findActiveByBrand($brand)) {
            return $active;
        }
        $last = $this->findOneBy(['brand' => $brand], ['id' => 'DESC']);

        return $last?->getTariff()?->getCode() === Tariff::CODE_FREE
            && in_array($last->getStatus(), [Subscription::STATUS_TRIAL, Subscription::STATUS_PAST_DUE], true)
            && $last->getCurrentPeriodStart() <= new \DateTimeImmutable() ? $last : null;
    }

    /**
     * Действующие подписки (см. Subscription::isActive: статус trial/active И период ещё
     * не истёк) сгруппированные по названию тарифа — для админ-дашборда.
     *
     * @return array<string, int> имя тарифа => количество
     */
    public function countActiveGroupedByTariff(): array
    {
        $rows = $this->activeQuery(new \DateTimeImmutable())
            ->select('t.name AS tariff', 'COUNT(s.id) AS c')
            ->join('s.tariff', 't')
            ->groupBy('t.name')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'c', 'tariff');
    }
}
