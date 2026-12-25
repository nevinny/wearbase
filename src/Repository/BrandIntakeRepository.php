<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\Product;
use App\Entity\SellerLegalEntity;
use App\Service\Moderation\ModerationLabels;
use App\Service\Moderation\ModerationPolicy;
use App\Service\Social\BrandGalleryImages;
use App\Service\Social\ReelsPermissions;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class BrandIntakeRepository
{
    public const STAGES = [
        'new' => 'Новое',
        'working' => 'В работе',
        'replied' => 'Ответили',
        'waiting' => 'Ждём бренд',
        'closed' => 'Завершено',
    ];

    public const FILTERS = [
        'manual' => 'Ручное решение', 'mail' => 'Почта не подтверждена',
        'incomplete' => 'Неполная публикация', 'reels' => 'Готовы к Reels',
        'photos' => 'Нужны фото или разрешение', 'inactive' => 'Давно без активности',
        'archived' => 'Архив', 'duplicates' => 'Объединения',
    ];

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private BrandGalleryImages $gallery,
        private ReelsPermissions $permissions,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(int:INTAKE_INACTIVE_DAYS)%')]
        private int $inactiveDays,
    ) {}

    public function weekly(\DateTimeImmutable $now): array
    {
        $registrations = $this->db->fetchAllAssociative(
            "SELECT m.*, b.status AS original_status, b.id AS original_id, b.title, b.merged_into_id
             FROM brand_moderation m JOIN brand b ON b.id=m.brand_id WHERE m.source='self_register'"
        );
        $weeks = [];
        foreach ($registrations as $row) {
            $start = new \DateTimeImmutable($row['created_at']);
            $week = $start->modify('monday this week')->format('Y-m-d');
            $deadline = $start->modify('+1 week');
            $bucket = match (true) {
                (bool) $row['is_test'] => 'tests',
                $row['merged_into_id'] || $this->legacyClaimTarget($row) => 'duplicates',
                !$row['observed'] => 'unknown',
                $deadline > $now => 'pending',
                default => 'eligible',
            };
            $weeks[$week][$bucket] = ($weeks[$week][$bucket] ?? 0) + 1;
            if ($bucket !== 'eligible') {
                continue;
            }
            $onTime = static fn (?string $date) => $date !== null && $date >= $row['created_at']
                && $date <= $deadline->format('Y-m-d H:i:s');
            if ($onTime($row['first_verified_at']) && $onTime($row['first_ready_at'])) {
                $weeks[$week]['activated'] = ($weeks[$week]['activated'] ?? 0) + 1;
            }
            foreach (['first_verified_at', 'first_ready_at', 'first_product_at', 'first_click_at', 'owner_returned_at'] as $field) {
                if ($onTime($row[$field])) {
                    $weeks[$week][$field] = ($weeks[$week][$field] ?? 0) + 1;
                }
            }
        }
        foreach ($this->db->fetchFirstColumn('SELECT created_at FROM brand_claim') as $created) {
            $week = (new \DateTimeImmutable($created))->modify('monday this week')->format('Y-m-d');
            $weeks[$week]['claims'] = ($weeks[$week]['claims'] ?? 0) + 1;
        }
        ksort($weeks);
        foreach ($weeks as $week => &$counts) {
            $counts += ['week' => $week, 'eligible' => 0, 'activated' => 0, 'pending' => 0,
                'claims' => 0, 'duplicates' => 0, 'unknown' => 0, 'tests' => 0];
            $counts['verified_only'] = ($counts['first_verified_at'] ?? 0) - $counts['activated'];
            $counts['ready_only'] = ($counts['first_ready_at'] ?? 0) - $counts['activated'];
            $counts['neither'] = $counts['eligible'] - $counts['activated'] - $counts['verified_only'] - $counts['ready_only'];
            $counts['rate'] = $counts['eligible'] ? $counts['activated'] / $counts['eligible'] : null;
        }

        return $weeks;
    }

    /** Одна запись на саморегистрацию, включая архив и удалённые дубли. */
    public function audit(): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT m.id, b.id AS original_id, b.title, b.status AS original_status,
                   b.slug AS original_slug, b.merged_into_id, b.publish_pending, m.status AS moderation,
                   b.updated_at AS brand_version, m.updated_at AS moderation_version,
                   m.verdict, m.analyze_attempts, m.intake_stage, m.admin_note
            FROM brand_moderation m JOIN brand b ON b.id = m.brand_id
            WHERE m.source = 'self_register' ORDER BY m.id
        SQL);
        foreach ($rows as &$row) {
            $target = $row['merged_into_id'] ?? $this->legacyClaimTarget($row) ?? $row['original_id'];
            unset($row['admin_note']);
            $row += $this->db->fetchAssociative(<<<'SQL'
                SELECT b.id AS target_id, b.slug, b.status, b.published_at,
                       (SELECT COUNT(*) FROM brand_user o WHERE o.brand_id=b.id AND o.role='owner'
                        AND o.accepted_at IS NOT NULL) AS owners,
                       (SELECT COUNT(*) FROM product p WHERE p.brand_id=b.id) AS products,
                       (SELECT COUNT(*) FROM product p WHERE p.brand_id=b.id AND p.status='active') AS active_products,
                       (SELECT COUNT(DISTINCT COALESCE(NULLIF(i.image,''),NULLIF(i.preview,'')))
                          FROM product_image i JOIN product p ON p.id=i.product_id
                         WHERE p.brand_id=b.id AND i.status='active') AS product_photos,
                       (SELECT COUNT(*) FROM brand_image i WHERE i.brand_id=b.id AND i.status='active') AS gallery_records,
                       u.id AS membership_id, u.user_id AS owner_id, c.email_verified_at, cl.id AS claim_id,
                       t.code AS tariff, s.id AS subscription_id, s.status AS subscription_status,
                       s.current_period_end, s.trial_ends_at
                FROM brand b
                LEFT JOIN brand_user u ON u.id=(SELECT MIN(o.id) FROM brand_user o
                    WHERE o.brand_id=b.id AND o.role='owner' AND o.accepted_at IS NOT NULL)
                LEFT JOIN client c ON c.id=u.user_id
                LEFT JOIN brand_claim cl ON cl.id=(SELECT MAX(x.id) FROM brand_claim x
                    WHERE x.brand_id=b.id AND x.user_id=u.user_id AND x.status='approved')
                LEFT JOIN subscription s ON s.id=(SELECT MAX(x.id) FROM subscription x WHERE x.brand_id=b.id)
                LEFT JOIN tariff t ON t.id=s.tariff_id
                WHERE b.id=?
            SQL, [$target]);
            $row['outcome'] = match (true) {
                $row['moderation'] === 'archived' => 'archived',
                $row['owners'] !== 1 => 'check_owners',
                $row['original_id'] !== $target => $row['claim_id'] && $row['status'] === 'active' ? 'transferred' : 'check_merge',
                $row['status'] === 'active' && $row['published_at'] !== null => 'published',
                default => $row['moderation'],
            };
        }

        unset($row);
        $counts = $this->em->getRepository(Product::class)->pricedCounts(array_column($rows, 'target_id'));
        foreach ($rows as &$row) {
            $brand = $this->em->find(Brand::class, $row['target_id']);
            $review = $this->em->getRepository(BrandModeration::class)->findOneByBrand($brand);
            $members = $this->em->getRepository(BrandUser::class);
            $owner = $row['owners'] === 1 ? $members->find($row['membership_id']) : null;
            $row['authority'] = $owner ? $members->ownerAuthority($owner) : null;
            $row['priced_products'] = $counts[$row['target_id']] ?? 0;
            $row['usable_slides'] = count(array_unique($this->gallery->paths($brand)));
            $seller = $this->em->getRepository(SellerLegalEntity::class)->findActiveForBrand($brand);
            $row['catalog_blockers'] = ModerationPolicy::forBrand($brand, $review);
            $row['sales_blockers'] = ModerationPolicy::salesBlockers(
                $row['authority'], $row['priced_products'] > 0, $seller?->getReadyPrimaryAccount() !== null,
            );
            $row['promotion_blockers'] = $this->permissions->blockers($brand, $row['usable_slides']);
            $row['proposals'] = array_keys(array_filter([
                'review_publication' => $brand->isPublished() && $row['catalog_blockers'] !== [],
                'clear_duplicate_pending' => $row['outcome'] === 'transferred' && $row['publish_pending']
                    && $row['original_status'] === 'deleted' && $row['merged_into_id'] === $row['target_id']
                    && $row['authority'] !== null,
                'reconcile_trial' => $row['subscription_status'] === 'trial' && $row['trial_ends_at'] !== null
                    && new \DateTimeImmutable($row['trial_ends_at']) <= new \DateTimeImmutable(),
            ]));
            $row['next'] = $this->nextStep($row + ['kind' => 'registration', 'brand_status' => $row['status']]);
        }
        unset($row);

        return $rows;
    }

    /** Сводка для планировщика. Детали доступны только в обычном аудите. */
    public function quality(): array
    {
        $tests = array_flip($this->db->fetchFirstColumn(
            "SELECT id FROM brand_moderation WHERE source='self_register' AND is_test=1"
        ));
        $errors = $warnings = [];
        $checked = 0;
        foreach ($this->audit() as $row) {
            if (isset($tests[$row['id']])) {
                continue;
            }
            ++$checked;
            $outcome = $row['outcome'];
            if (in_array($outcome, ['check_owners', 'check_merge'], true)) {
                $errors[$outcome] = ($errors[$outcome] ?? 0) + 1;
            }
            if ($row['publish_pending'] && ($row['original_status'] === 'deleted'
                || $row['merged_into_id'] || in_array($outcome, ['archived', 'rejected'], true))) {
                $errors['unsafe_pending'] = ($errors['unsafe_pending'] ?? 0) + 1;
            }
            foreach (array_diff($row['proposals'], ['clear_duplicate_pending']) as $reason) {
                $warnings[$reason] = ($warnings[$reason] ?? 0) + 1;
            }
        }

        return ['checked' => $checked, 'errors' => $errors, 'warnings' => $warnings];
    }

    /** Снимок отдельного dry-run служит журналом прежних значений. Другие предложения остаются ручными. */
    public function clearDuplicatePending(array $snapshot): array
    {
        return $this->db->transactional(function (Connection $db) use ($snapshot): array {
            $changed = [];
            $before = array_column($snapshot, null, 'id');
            foreach ($this->audit() as $row) {
                if (!in_array('clear_duplicate_pending', $row['proposals'], true)) {
                    continue;
                }
                $old = $before[$row['id']] ?? null;
                ksort($row);
                if (!$old) {
                    continue;
                }
                ksort($old);
                if ($old !== $row) {
                    continue;
                }
                $count = $db->executeStatement(<<<'SQL'
                    UPDATE brand SET publish_pending=0
                    WHERE id=? AND updated_at=? AND status='deleted' AND merged_into_id=? AND publish_pending=1
                      AND EXISTS (SELECT 1 FROM brand_moderation m
                                  WHERE m.brand_id=? AND m.source='self_register' AND m.updated_at=?)
                      AND NOT EXISTS (SELECT 1 FROM product p WHERE p.brand_id=?)
                      AND NOT EXISTS (SELECT 1 FROM brand_user u WHERE u.brand_id=?)
                SQL, [$row['original_id'], $row['brand_version'], $row['target_id'], $row['original_id'],
                    $row['moderation_version'], $row['original_id'], $row['original_id']]);
                if ($count === 1) {
                    $changed[] = $row['original_id'];
                }
            }

            return $changed;
        });
    }

    // Исторические переносы без merged_into_id. Нужны явная ссылка на claim,
    // совпадающее название и действующий владелец. Только для отчёта.
    private function legacyClaimTarget(array $row): ?int
    {
        if ($row['original_status'] !== 'deleted'
            || !preg_match('/\bclaim\s*#?\s*(\d+)\b/iu', $row['admin_note'] ?? '', $match)) {
            return null;
        }
        $id = $this->db->fetchOne(<<<'SQL'
            SELECT b.id FROM brand_claim cl JOIN brand b ON b.id=cl.brand_id
            JOIN brand_user u ON u.brand_id=b.id AND u.user_id=cl.user_id
            WHERE cl.id=? AND cl.status='approved' AND u.role='owner' AND u.accepted_at IS NOT NULL
                AND b.title=? AND b.status='active'
        SQL, [$match[1], $row['title']]);

        return $id === false ? null : (int) $id;
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $leads = $this->db->fetchAllAssociative(
            'SELECT id, email, source, brand_name AS title, website, created_at, intake_stage, intake_note, intake_updated_at
             FROM landing_lead ORDER BY id DESC'
        );
        $registrations = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT m.id, m.created_at, m.recheck_requested_at, m.decided_at, m.intake_stage, m.intake_note, m.intake_updated_at,
                   m.status AS moderation, m.verdict, m.missing, m.red_flags, m.control_proof,
                   (SELECT bl.link_url FROM brand_link bl WHERE bl.brand_id = b.id
                    AND bl.link_type = 'website' AND bl.status = 'active' ORDER BY bl.id LIMIT 1) AS website,
                   b.id AS brand_id, b.title, b.slug, b.status AS brand_status,
                   c.email, c.email_verified_at
              FROM brand_moderation m
              JOIN brand b ON b.id = m.brand_id
              LEFT JOIN brand_user bu ON bu.id = (
                  SELECT MIN(o.id) FROM brand_user o
                  WHERE o.brand_id = m.brand_id AND o.role = 'owner' AND o.accepted_at IS NOT NULL
              )
              LEFT JOIN client c ON c.id = bu.user_id
             WHERE m.source = 'self_register'
        SQL);

        $facts = array_column($this->audit(), null, 'id');
        // Один и тот же адрес может представлять несколько марок. Не склеиваем по одному названию или домену.
        $byEmail = [];
        foreach ($registrations as $index => $r) {
            if ($r['email']) {
                $byEmail[mb_strtolower($r['email'])][] = $index;
            }
        }
        $rows = [];
        foreach ($leads as $lead) {
            $matches = $byEmail[mb_strtolower($lead['email'])] ?? [];
            if ($lead['title']) {
                $matches = array_values(array_filter($matches, static fn (int $i): bool =>
                    mb_strtolower(trim($registrations[$i]['title'])) === mb_strtolower(trim($lead['title']))
                ));
            }
            if (count($matches) === 1 && !isset($registrations[$matches[0]]['lead'])) {
                $registrations[$matches[0]]['lead'] = $lead;
            } else {
                $rows[] = $lead + ['kind' => 'lead'];
            }
        }
        foreach ($registrations as $r) {
            $lead = $r['lead'] ?? null;
            if ($lead && $lead['intake_updated_at'] > $r['intake_updated_at']) {
                foreach (['intake_stage', 'intake_updated_at', 'intake_note'] as $field) {
                    $r[$field] = $lead[$field];
                }
            }
            $r['website'] ??= $lead['website'] ?? null;
            $current = $facts[$r['id']];
            $missing = json_decode($r['missing'] ?? '[]', true) ?? [];
            $flags = json_decode($r['red_flags'] ?? '[]', true) ?? [];
            if ($current['priced_products'] > 0) {
                $missing = array_diff($missing, ['price']);
                $flags = array_diff($flags, ['product_without_price']);
            }
            if ($current['outcome'] === 'transferred') {
                $r['brand_id'] = $current['target_id'];
                $r['slug'] = $current['slug'];
                $r['brand_status'] = $current['status'];
                $r['email_verified_at'] = $current['email_verified_at'];
                $r['email'] = $this->db->fetchOne('SELECT email FROM client WHERE id=?', [$current['owner_id']]);
                $missing = $flags = [];
            }
            $rows[] = $r + [
                'kind' => 'registration',
                'issues' => array_merge(ModerationLabels::missing($missing), ModerationLabels::flags($flags)),
            ] + $current;
        }

        $consents = $this->db->fetchFirstColumn(<<<'SQL'
            SELECT email FROM brand_marketing_consent WHERE confirmed_at IS NOT NULL AND unsubscribed_at IS NULL
            UNION ALL
            SELECT email FROM brand_report_request
            WHERE email_verified_at IS NOT NULL AND marketing_consent IS NOT NULL AND unsubscribed_at IS NULL
        SQL);
        $subscribers = array_fill_keys(array_map('strtolower', $consents), true);
        $cutoff = (new \DateTimeImmutable())->modify("-$this->inactiveDays days")->format('Y-m-d H:i:s');
        foreach ($rows as &$row) {
            $row['activity'] = max($row['created_at'], $row['intake_updated_at'], $row['lead']['created_at'] ?? null,
                $row['recheck_requested_at'] ?? null, $row['decided_at'] ?? null, $row['email_verified_at'] ?? null, $row['published_at'] ?? null);
            $registration = $row['kind'] === 'registration';
            $archived = ($row['outcome'] ?? '') === 'archived';
            $open = $registration && !$archived && $row['moderation'] !== 'rejected';
            $published = $registration && $row['brand_status'] === 'active';
            $row['filters'] = array_keys(array_filter([
                'manual' => $open && ($row['moderation'] === 'reviewed' || in_array($row['outcome'], ['check_merge', 'check_owners'], true)
                    || in_array('review_publication', $row['proposals'], true)),
                'mail' => $open && !$row['email_verified_at'],
                'incomplete' => $published && $row['catalog_blockers'] !== [],
                'reels' => $open && $published && !$row['promotion_blockers'],
                'photos' => $open && $published && $row['promotion_blockers'] !== [],
                'inactive' => !$archived && $row['intake_stage'] !== 'closed' && $row['activity'] < $cutoff,
                'archived' => $archived,
                'duplicates' => $registration && $row['original_id'] !== $row['target_id'],
            ]));
            $row['subscribed'] = isset($subscribers[strtolower($row['email'] ?? '')]);
            $row['next'] = $this->nextStep($row);
        }
        unset($row);
        usort($rows, static fn (array $a, array $b) => $b['created_at'] <=> $a['created_at']);

        return $rows;
    }

    private function nextStep(array $row): string
    {
        if ($row['kind'] === 'lead') {
            return match ($row['intake_stage']) {
                'closed' => 'Обращение закрыто',
                'waiting' => 'Дождаться ответа бренда',
                'replied' => 'Проверить ответ и регистрацию',
                default => 'Найти карточку и ответить заявителю',
            };
        }
        $gaps = $row['catalog_blockers'];
        $task = match (true) {
            $row['outcome'] === 'archived' => 'Оставить в архиве до повторной подачи',
            in_array($row['outcome'], ['check_merge', 'check_owners', 'rejected'], true) => 'Вручную сверить решение и права',
            $row['brand_status'] === 'active' => match (true) {
                !array_diff(['logo', 'description', 'links'], $gaps) && !$row['products'] => 'Вручную решить судьбу пустой карточки',
                in_array('links', $gaps, true) => 'Запросить официальный источник',
                (bool) array_intersect(['logo', 'description'], $gaps) => 'Дополнить карточку по официальному источнику',
                !$row['products'] => 'Предложить добавить товары',
                !$row['priced_products'] => 'Проверить цены товаров и активных вариантов',
                $row['promotion_blockers'] !== [] => 'Проверить фотографии и разрешение на использование',
                default => 'Передать на редакторскую проверку',
            },
            in_array('links', $gaps, true) => 'Запросить официальный источник',
            in_array('identity', $gaps, true) => 'Проверить связь указанного источника с брендом',
            !$row['email_verified_at'] => 'Проверить подтверждение почты владельца',
            $row['moderation'] === 'approved' => 'Проверить очередь публикации',
            $row['moderation'] === 'queued' => 'Дождаться премодерации',
            $row['moderation'] === 'changes_requested' => 'Проверить исправления бренда',
            default => 'Принять решение по премодерации',
        };

        return $task;
    }

    public function save(string $kind, int $id, string $stage, string $note): bool
    {
        $table = match ($kind) {
            'lead' => 'landing_lead',
            'registration' => 'brand_moderation',
        };
        $where = ['id' => $id];
        if ($kind === 'registration') {
            $where['source'] = 'self_register';
        }
        $updated = $this->db->update($table, [
            'intake_stage' => $stage,
            'intake_note' => $note !== '' ? $note : null,
            'intake_updated_at' => date('Y-m-d H:i:s'),
        ], $where);

        // MySQL может вернуть ноль при повторном сохранении той же заметки в ту же секунду.
        return $updated > 0 || (bool) $this->db->fetchOne(
            "SELECT 1 FROM $table WHERE id = ?" . ($kind === 'registration' ? " AND source = 'self_register'" : ''),
            [$id],
        );
    }
}
