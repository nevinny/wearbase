<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BrandModeration>
 */
class BrandModerationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BrandModeration::class);
    }

    public function recordOwnerVisit(Brand $brand, \DateTimeImmutable $at): void
    {
        $stamp = $at->format('Y-m-d H:i:s');
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE brand_moderation SET owner_returned_at=CASE WHEN first_visit_at IS NOT NULL THEN ? END,
                first_visit_at=COALESCE(first_visit_at, ?)
             WHERE brand_id=? AND observed=1 AND source='self_register' AND owner_returned_at IS NULL",
            [$stamp, $stamp, $brand->getId()],
        );
    }

    public function findOneByBrand(Brand $brand): ?BrandModeration
    {
        return $this->findOneBy(['brand' => $brand]);
    }

    /** @return BrandModeration[] */
    public function dueForReminder(\DateTimeImmutable $now, int $hour, int $window): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.ownerReminderHour < :hour AND m.source = :source')
            ->andWhere('m.createdAt <= :due AND m.createdAt > :expired')
            ->setParameter('hour', $hour)
            ->setParameter('source', BrandModeration::SOURCE_SELF_REGISTER)
            ->setParameter('due', $now->modify("-$hour hours"))
            ->setParameter('expired', $now->modify('-'.($hour + $window).' hours'))
            ->getQuery()->getResult();
    }

    /** Очередь на анализ, старейшие первыми. */
    public function findQueued(int $limit): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.status = :status')
            ->setParameter('status', BrandModeration::STATUS_QUEUED)
            ->andWhere('m.settleAfter IS NULL OR m.settleAfter <= :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('m.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * `reviewed` без решения дольше $cutoff — админу пора напомнить. Троттлинг тем же
     * $cutoff: не дёргаем, если уже напоминали недавно (app:moderation:timeouts).
     *
     * @return BrandModeration[]
     */
    public function findOverdueReviewed(\DateTimeInterface $cutoff): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.status = :status')
            ->andWhere('m.decidedAt IS NULL')
            ->andWhere('m.analyzedAt < :cutoff')
            ->andWhere('(m.remindedAt IS NULL OR m.remindedAt < :cutoff)')
            ->setParameter('status', BrandModeration::STATUS_REVIEWED)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.analyzedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** `queued` дольше $cutoff — очередь либо не трогается анализатором, либо застряла на ручной. @return BrandModeration[] */
    public function findStalledQueued(\DateTimeInterface $cutoff): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.status = :status')
            ->andWhere('m.createdAt < :cutoff')
            ->setParameter('status', BrandModeration::STATUS_QUEUED)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** `changes_requested` без ответа владельца дольше $cutoff — архивируем (см. STATUS_ARCHIVED). @return BrandModeration[] */
    public function findStaleChangesRequested(\DateTimeInterface $cutoff): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.status = :status')
            ->andWhere('m.decidedAt < :cutoff')
            ->setParameter('status', BrandModeration::STATUS_CHANGES_REQUESTED)
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.decidedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Снимок очереди премодерации для админ-дашборда: сколько ждёт первичного разбора
     * (queued), сколько ждёт РЕШЕНИЯ администратора (reviewed без decided_at) и сколько
     * из них с красными флагами. redFlags — JSON-массив; ApplicationMatcher пишет '[]'
     * (не NULL), когда ничего не нашёл (см. setRedFlags в BrandIngestController), поэтому
     * непустоту проверяем длиной сериализации (> 2 символа '[]'), а не IS NOT NULL.
     *
     * @return array{queued:int, oldestQueuedAt:?\DateTimeImmutable, reviewedAwaiting:int, redFlagged:int}
     */
    public function dashboardSnapshot(): array
    {
        $db = $this->getEntityManager()->getConnection();

        $queued = $db->fetchAssociative(
            "SELECT COUNT(*) c, MIN(created_at) oldest FROM brand_moderation WHERE status = ?",
            [BrandModeration::STATUS_QUEUED],
        ) ?: ['c' => 0, 'oldest' => null];

        $reviewed = $db->fetchAssociative(
            "SELECT COUNT(*) c, SUM(red_flags IS NOT NULL AND LENGTH(red_flags) > 2) flagged
             FROM brand_moderation WHERE status = ? AND decided_at IS NULL",
            [BrandModeration::STATUS_REVIEWED],
        ) ?: ['c' => 0, 'flagged' => 0];

        return [
            'queued'           => (int) $queued['c'],
            'oldestQueuedAt'   => $queued['oldest'] ? new \DateTimeImmutable((string) $queued['oldest']) : null,
            'reviewedAwaiting' => (int) $reviewed['c'],
            'redFlagged'       => (int) ($reviewed['flagged'] ?? 0),
        ];
    }
}
