<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\Moderation\ModerationPolicy;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Psr\Clock\ClockInterface;

final readonly class BrandTrafficRepository
{
    public const IMPRESSION = 'catalog_impression';
    public const PAGE = 'page_view';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    public function record(string $event, array $ids): void
    {
        if (!in_array($event, [self::IMPRESSION, self::PAGE], true) || !$ids) {
            return;
        }
        $upsert = $this->db->getDatabasePlatform() instanceof SQLitePlatform
            ? ' ON CONFLICT(brand_id,day,event_type) DO UPDATE SET cnt=cnt+1'
            : ' ON DUPLICATE KEY UPDATE cnt=cnt+1';
        $this->db->executeStatement(
            "INSERT INTO brand_event_daily (brand_id, day, event_type, cnt)
             SELECT id, ?, ?, 1 FROM brand WHERE id IN (?) AND status='active' AND closed_at IS NULL AND merged_into_id IS NULL" . $upsert,
            [$this->clock->now()->format('Y-m-d'), $event, $ids],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::INTEGER],
        );
    }

    /** Даты включительно. До первого наблюдения нет основания показывать нули. */
    public function summary(int $brandId, \DateTimeImmutable $from, \DateTimeImmutable $through): array
    {
        $start = $from->format('Y-m-d');
        $end = $through->format('Y-m-d');
        if ($start > $end) {
            throw new \InvalidArgumentException('Проверьте период отчёта');
        }
        $starts = $this->db->fetchAllKeyValue('SELECT event_type, MIN(day) FROM brand_event_daily GROUP BY event_type');
        $counts = $this->db->fetchAllKeyValue(
            'SELECT event_type, SUM(cnt) FROM brand_event_daily WHERE brand_id=? AND day BETWEEN ? AND ? GROUP BY event_type',
            [$brandId, $start, $end],
        );
        $clickStart = $this->db->fetchOne('SELECT MIN(created_at) FROM brand_outbound_click');
        $starts['website'] = $starts['social'] = $clickStart ? substr($clickStart, 0, 10) : null;
        $clicks = $this->db->fetchAllKeyValue(
            'SELECT link_type, COUNT(*) FROM brand_outbound_click WHERE brand_id=? AND created_at>=? AND created_at<? AND ua_hash IS NOT NULL GROUP BY link_type',
            [$brandId, $start, $through->modify('+1 day')->format('Y-m-d')],
        );
        $counts['website'] = $clicks['website'] ?? 0;
        $counts['social'] = array_sum(array_intersect_key($clicks, array_flip(ModerationPolicy::SOCIAL_TYPES)));
        $metrics = [];
        foreach ([self::IMPRESSION, self::PAGE, 'website', 'social'] as $event) {
            $since = $starts[$event] ?? null;
            $metrics[$event] = [
                'since' => $since,
                'value' => $since && $since <= $end ? (int) ($counts[$event] ?? 0) : null,
                'complete' => $since && $since < $start && $end < $this->clock->now()->format('Y-m-d'),
            ];
        }

        return compact('start', 'end', 'metrics');
    }
}
