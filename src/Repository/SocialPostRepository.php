<?php

namespace App\Repository;

use App\Entity\Brand;
use App\Entity\SocialChannel;
use App\Entity\SocialPost;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SocialPost>
 */
class SocialPostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SocialPost::class);
    }

    /**
     * Атомарно заклеймить пачку scheduled-постов, готовых к публикации (scheduled_at <= NOW())
     * на каналах указанного egress-хоста. SELECT FOR UPDATE SKIP LOCKED → UPDATE в одной
     * транзакции, чтобы параллельные тики не публиковали один пост дважды.
     * Зеркало BrandSourceUrlRepository::claimPending.
     *
     * @return SocialPost[] заклейменные (status=publishing), порядок priority DESC, scheduled_at ASC
     */
    public function claimDue(string $host, int $batch): array
    {
        $em = $this->getEntityManager();
        $conn = $em->getConnection();

        return $em->wrapInTransaction(function () use ($em, $conn, $host, $batch) {
            $ids = $conn->fetchFirstColumn(
                'SELECT p.id FROM social_post p
                   JOIN social_channel c ON c.id = p.channel_id
                  WHERE p.status = :scheduled AND p.external_id IS NULL AND p.ig_publish_container IS NULL
                    AND c.enabled = 1
                    AND c.publish_via <> :castbase
                    AND c.egress_host = :host
                    AND p.scheduled_at IS NOT NULL
                    AND p.scheduled_at <= NOW()
                  ORDER BY p.priority DESC, p.scheduled_at ASC
                  LIMIT :batch
                  FOR UPDATE SKIP LOCKED',
                [
                    'scheduled' => SocialPost::STATUS_SCHEDULED,
                    'host'      => $host,
                    'castbase'  => SocialChannel::VIA_CASTBASE,
                    'batch'     => $batch,
                ],
                [
                    'scheduled' => \PDO::PARAM_STR,
                    'host'      => \PDO::PARAM_STR,
                    'castbase'  => \PDO::PARAM_STR,
                    'batch'     => \PDO::PARAM_INT,
                ],
            );

            if ($ids === []) {
                return [];
            }

            $conn->executeStatement(
                'UPDATE social_post
                    SET status = :publishing, claimed_at = NOW()
                  WHERE id IN (:ids)',
                ['publishing' => SocialPost::STATUS_PUBLISHING, 'ids' => $ids],
                ['publishing' => \PDO::PARAM_STR, 'ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
            );

            $rows = $this->createQueryBuilder('p')
                ->where('p.id IN (:ids)')
                ->setParameter('ids', $ids)
                ->orderBy('p.priority', 'DESC')
                ->addOrderBy('p.scheduledAt', 'ASC')
                ->getQuery()
                ->getResult();

            foreach ($rows as $row) {
                $em->refresh($row);
            }

            return $rows;
        });
    }

    /**
     * Забрать КОНКРЕТНЫЙ scheduled-пост, не дожидаясь его времени — ручной прогон
     * («опубликовать сейчас» для проверки формата). Канал/egress не проверяем: id указан
     * человеком осознанно. Пустой массив — поста нет или он уже не scheduled.
     *
     * @return list<SocialPost>
     */
    public function claimOne(int $id): array
    {
        $em = $this->getEntityManager();

        $affected = $em->getConnection()->executeStatement(
            'UPDATE social_post
                SET status = :publishing, claimed_at = NOW()
              WHERE id = :id AND status = :scheduled AND external_id IS NULL AND ig_publish_container IS NULL',
            [
                'publishing' => SocialPost::STATUS_PUBLISHING,
                'scheduled'  => SocialPost::STATUS_SCHEDULED,
                'id'         => $id,
            ],
        );

        if ($affected === 0) {
            return [];
        }

        $post = $this->find($id);
        if ($post === null) {
            return [];
        }
        $em->refresh($post);

        return [$post];
    }

    /**
     * Посты каналов publish_via=castbase, которые пора передавать: scheduled со временем ≤ $horizon,
     * либо уже handed_off, но POST /v1/posts ещё не удался (castbase_post_id IS NULL) — повтор.
     * Портативный DQL (без NOW()): $horizon считает вызывающий.
     *
     * @return list<SocialPost>
     */
    public function findForHandoff(\DateTimeInterface $horizon): array
    {
        return $this->createQueryBuilder('p')
            ->join('p.channel', 'c')
            ->where('c.publishVia = :via')
            ->andWhere('p.reelsConsentId IS NULL AND p.igPublishContainer IS NULL AND p.externalId IS NULL')
            ->andWhere('c.enabled = true')
            ->andWhere('(p.status = :scheduled AND p.scheduledAt IS NOT NULL AND p.scheduledAt <= :horizon)'
                . ' OR (p.status = :handedOff AND p.castbasePostId IS NULL)')
            ->setParameter('via', SocialChannel::VIA_CASTBASE)
            ->setParameter('scheduled', SocialPost::STATUS_SCHEDULED)
            ->setParameter('handedOff', SocialPost::STATUS_HANDED_OFF)
            ->setParameter('horizon', $horizon)
            ->orderBy('p.priority', 'DESC')
            ->addOrderBy('p.scheduledAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Условный UPDATE scheduled → handed_off: ровно один из конкурирующих запусков получает true
     * и вправе передать пост в castbase.
     */
    public function claimForHandoff(int $id, \DateTimeInterface $now): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE social_post SET status = :handedOff, claimed_at = :now WHERE id = :id AND status = :scheduled AND reels_consent_id IS NULL AND ig_publish_container IS NULL AND external_id IS NULL',
            [
                'handedOff' => SocialPost::STATUS_HANDED_OFF,
                'scheduled' => SocialPost::STATUS_SCHEDULED,
                'now'       => $now->format('Y-m-d H:i:s'),
                'id'        => $id,
            ],
        );
        if ($affected > 0) {
            $post = $this->find($id);
            $post !== null && $this->getEntityManager()->refresh($post);
        }

        return $affected > 0;
    }

    /**
     * Вернуть протухшие publishing-посты (claimed дольше $minutes) в scheduled.
     * Ловит тики, упавшие после claim, но до публикации.
     */
    public function reclaimStale(int $minutes): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE social_post
                SET status = CASE WHEN ig_publish_container IS NULL THEN :scheduled ELSE :held END, claimed_at = NULL
              WHERE status = :publishing
                AND claimed_at IS NOT NULL
                AND claimed_at < (NOW() - INTERVAL :minutes MINUTE)',
            [
                'scheduled'  => SocialPost::STATUS_SCHEDULED,
                'publishing' => SocialPost::STATUS_PUBLISHING,
                'held'       => SocialPost::STATUS_HELD,
                'minutes'    => $minutes,
            ],
            [
                'scheduled'  => \PDO::PARAM_STR,
                'publishing' => \PDO::PARAM_STR,
                'minutes'    => \PDO::PARAM_INT,
            ],
        );
    }

    /** Сколько постов канала опубликовано за сегодня (для дрип-каденса publish-tick). */
    public function countPublishedToday(SocialChannel $channel): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.channel = :ch')
            ->andWhere('p.publishedAt >= :startOfDay')
            ->andWhere('p.status IN (:done)')
            ->setParameter('ch', $channel)
            ->setParameter('startOfDay', new \DateTime('today'))
            ->setParameter('done', [SocialPost::STATUS_PUBLISHED, SocialPost::STATUS_DONE])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Сколько медиа опубликовано на канале за последние 24ч (хард-лимит площадки, напр. IG 25/24ч). */
    public function countPublishedLast24h(SocialChannel $channel): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.channel = :ch')
            ->andWhere('p.publishedAt >= :since')
            ->andWhere('p.status IN (:done)')
            ->setParameter('ch', $channel)
            ->setParameter('since', new \DateTime('-24 hours'))
            ->setParameter('done', [SocialPost::STATUS_PUBLISHED, SocialPost::STATUS_DONE])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Сколько постов с брендом уже создано — стартовое смещение ротации пула брендов
     * в планировщике (иначе курсор сбрасывался в 0 на каждом прогоне → один и тот же бренд).
     */
    public function countWithBrand(): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.brand IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Сколько постов этой рубрики уже создано — детерминированный курсор ротации записей
     * config-сида рубрики (напр. departed_brands.yaml), зеркало countWithBrand().
     */
    public function countByRubric(string $rubric): int
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.rubric = :r')
            ->setParameter('r', $rubric)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Fallback-атрибуция клика без utm_content (старые/битые ссылки): последний
     * опубликованный пост этой платформы+рубрики, чей published_at <= момента клика
     * и не старше $maxAgeDays от него (app:social:ingest-clicks).
     */
    public function findForClickAttribution(string $platform, string $rubric, \DateTimeInterface $clickAt, int $maxAgeDays): ?SocialPost
    {
        $earliest = (clone $clickAt)->modify("-{$maxAgeDays} days");

        return $this->createQueryBuilder('p')
            ->join('p.channel', 'c')
            ->where('c.platform = :platform')
            ->andWhere('p.rubric = :rubric')
            ->andWhere('p.publishedAt IS NOT NULL')
            ->andWhere('p.publishedAt <= :clickAt')
            ->andWhere('p.publishedAt >= :earliest')
            ->setParameter('platform', $platform)
            ->setParameter('rubric', $rubric)
            ->setParameter('clickAt', $clickAt)
            ->setParameter('earliest', $earliest)
            ->orderBy('p.publishedAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Опубликованные посты каналов (IN) с внешним id, чей published_at не старше $since —
     * кандидаты сбора метрик (app:social:collect-metrics). Свежие сначала — им дают
     * досмотреться, а метрики старых уже стабилизировались.
     *
     * @param list<SocialChannel> $channels
     * @return SocialPost[]
     */
    public function findPublishedForMetrics(array $channels, \DateTimeInterface $since, int $limit): array
    {
        if ($channels === []) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->where('p.channel IN (:channels)')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.externalId IS NOT NULL')
            ->andWhere("p.externalId != ''")
            ->andWhere('p.publishedAt >= :since')
            ->setParameter('channels', $channels)
            ->setParameter('statuses', [SocialPost::STATUS_PUBLISHED, SocialPost::STATUS_DONE])
            ->setParameter('since', $since)
            ->orderBy('p.publishedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Опубликованные IG-посты с заданным кодовым словом (comment_keyword в script_json) за окно ответа.
     * JSON не фильтруем в SQL — постов за 7 дней единицы, проверка в PHP переносимее (SQLite в тестах).
     *
     * @param list<SocialChannel> $channels
     * @return SocialPost[]
     */
    public function findPublishedWithCommentKeyword(array $channels, \DateTimeInterface $since): array
    {
        if ($channels === []) {
            return [];
        }

        $posts = $this->createQueryBuilder('p')
            ->where('p.channel IN (:channels)')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere("p.externalId IS NOT NULL AND p.externalId != ''")
            ->andWhere('p.publishedAt >= :since')
            ->andWhere('p.scriptJson LIKE :marker')
            ->setParameter('channels', $channels)
            ->setParameter('statuses', [SocialPost::STATUS_PUBLISHED, SocialPost::STATUS_DONE])
            ->setParameter('since', $since)
            ->setParameter('marker', '%"comment_keyword"%')
            ->orderBy('p.publishedAt', 'DESC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter($posts, static fn (SocialPost $p) => $p->commentKeywordConfig() !== null));
    }

    /**
     * Последний пост этого бренда с уже собранным сценарием слайдов (script_json) —
     * SocialGenerateCommand переиспользует его текст между каруселью и Reels одного бренда
     * (LLM недетерминирован, повторный вызов дал бы другие факты) и между регенерациями поста.
     */
    public function findLatestScriptForBrand(Brand $brand): ?SocialPost
    {
        return $this->createQueryBuilder('p')
            ->where('p.brand = :brand')
            ->andWhere('p.scriptJson IS NOT NULL')
            ->andWhere("p.scriptJson != ''")
            ->setParameter('brand', $brand)
            ->orderBy('p.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function lockCalendar(SocialChannel $channel): void
    {
        $db = $this->getEntityManager()->getConnection();
        if ($db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $db->executeStatement('UPDATE social_channel SET id=id WHERE id=?', [$channel->getId()]);
        } else {
            $db->fetchOne('SELECT id FROM social_channel WHERE id=? FOR UPDATE', [$channel->getId()]);
        }
    }

    public function calendar(SocialChannel $channel, \DateTimeImmutable $from): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT scheduled_at, published_at, media_type, rubric, reels_consent_id FROM social_post
             WHERE channel_id=? AND (scheduled_at>=? OR published_at>=?)',
            [$channel->getId(), $from->format('Y-m-d H:i:s'), $from->format('Y-m-d H:i:s')],
        );
    }

    public function reviewedReels(SocialChannel $channel): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT p.id FROM social_post p JOIN brand b ON b.id=p.brand_id
             WHERE p.channel_id=? AND p.rubric='brand_reels' AND p.status='qa_ok'
               AND p.reels_consent_id IS NOT NULL AND p.reels_review IS NOT NULL AND p.scheduled_at IS NULL
               AND p.external_id IS NULL AND p.publish_attempts=0 AND p.published_at IS NULL
               AND b.status='active' AND b.merged_into_id IS NULL AND b.closed_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM social_post x WHERE x.channel_id=p.channel_id AND x.brand_id=p.brand_id
                 AND x.rubric=p.rubric AND x.id<>p.id AND (x.scheduled_at IS NOT NULL OR x.external_id IS NOT NULL
                    OR x.publish_attempts>0 OR x.status IN ('published','done','publish_failed','publishing','handed_off')))
             ORDER BY p.id",
            [$channel->getId()],
        );

        return $ids ? $this->findBy(['id' => $ids], ['id' => 'ASC']) : [];
    }

    /** Уже есть пост этой рубрики на этот день у канала? (дедуп при планировании). */
    public function existsForSlot(SocialChannel $channel, string $rubric, \DateTimeInterface $dayStart): bool
    {
        $dayEnd = (clone $dayStart)->modify('+1 day');

        return null !== $this->createQueryBuilder('p')
            ->select('p.id')
            ->where('p.channel = :ch')
            ->andWhere('p.rubric = :r')
            ->andWhere('p.scheduledAt >= :s AND p.scheduledAt < :e')
            ->setParameter('ch', $channel)
            ->setParameter('r', $rubric)
            ->setParameter('s', $dayStart)
            ->setParameter('e', $dayEnd)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
