<?php

declare(strict_types=1);

namespace App\Service\Campaign;

use App\Entity\NewsletterSubscriber;
use App\Entity\User;
use App\Service\BrandReportInbox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class NewYearTracking
{
    public const CODE = 'new_year_2027';
    public const SEGMENTS = ['brand', 'customer'];
    public const PRODUCT_METRICS = [
        'report_view' => 'Открыт разбор', 'brand_edit' => 'Карточка обновлена',
        'wardrobe_open' => 'Открыт гардероб', 'item_added' => 'Вещь добавлена',
        'outfit_created' => 'Образ создан', 'bonus_used' => 'Использована бонусная подсказка',
    ];
    public const ACCOUNT_METRICS = ['greeting_view' => 'Показано поздравление', ...self::PRODUCT_METRICS];
    public const METRICS = [
        'reserved' => 'Зарезервировано', 'sent' => 'Принято сервисом', 'failed' => 'Ошибка отправки',
        'delivered' => 'Доставлено', 'bounce' => 'Ошибка доставки', 'open' => 'Открытия (оценка)',
        'gift' => 'Кнопка подарка', ...self::PRODUCT_METRICS,
        'instagram' => 'Переход в Instagram', 'telegram' => 'Переход в Telegram',
        'bot_start' => 'Запуск бота', 'bot_message' => 'Первое сообщение', 'unsubscribe' => 'Отписка',
    ];

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
        #[Autowire('%kernel.secret%')] private string $secret,
        private LoggerInterface $logger,
        private EntityManagerInterface $em,
        private BrandReportInbox $inbox,
    ) {}

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function active(): bool
    {
        return NewYearGifts::inWindow($this->clock->now());
    }

    /** Permanent claim before handing off to the provider, including ambiguous timeouts. */
    public function reserve(User $user, string $segment): ?string
    {
        if (!in_array($segment, self::SEGMENTS, true) || !$user->getId() || !$user->getEmail()) {
            throw new \InvalidArgumentException('Invalid campaign recipient');
        }
        if (!$this->db->fetchOne('SELECT code FROM email_campaign WHERE code = ?', [self::CODE])) {
            try {
                $this->db->insert('email_campaign', ['code' => self::CODE]);
            } catch (UniqueConstraintViolationException) {
                // The other worker created the campaign first.
            }
        }
        $token = bin2hex(random_bytes(16));
        try {
            $this->db->insert('campaign_recipient', [
                'campaign_id' => self::CODE, 'user_id' => $user->getId(), 'segment' => $segment,
                'email_hash' => hash('sha256', mb_strtolower(trim($user->getEmail()))),
                'token' => $token, 'bot_token' => bin2hex(random_bytes(16)), 'reserved_at' => $this->now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $token;
    }

    public function recipient(string $token): ?array
    {
        return $this->db->fetchAssociative(
            'SELECT id, user_id, email_hash, segment, sent_at, bot_token FROM campaign_recipient WHERE campaign_id=? AND token=?',
            [self::CODE, $token],
        ) ?: null;
    }

    public function sent(string $token, string $taskId): void
    {
        if (trim($taskId) === '') {
            throw new \InvalidArgumentException('Missing RuSender task ID');
        }
        $this->db->executeStatement('UPDATE campaign_recipient SET task_id=?, sent_at=? WHERE campaign_id=? AND token=? AND sent_at IS NULL',
            [$taskId, $this->now(), self::CODE, $token]);
    }

    public function failed(string $token): void
    {
        $this->record($token, 'failed');
    }

    public function record(string $token, string $event): void
    {
        $recipient = $this->recipient($token);
        if ($recipient && ($recipient['sent_at'] || $event === 'failed')) {
            $this->first((int) $recipient['id'], $event);
        }
    }

    private function first(int $id, string $event): bool
    {
        try {
            $this->db->insert('campaign_event', ['recipient_id' => $id, 'kind' => $event, 'occurred_at' => $this->now()]);
            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    public function recordForUser(User $user, string $event): void
    {
        if (!$this->active() || !$user->getId()) {
            return;
        }
        try {
            if ($event === 'greeting_view') {
                if (!$this->db->fetchOne("SELECT 1 FROM campaign_account_event WHERE campaign_code=? AND user_id=? AND kind='greeting_view'", [self::CODE, $user->getId()])) {
                    $this->db->insert('campaign_account_event', [
                        'campaign_code' => self::CODE, 'user_id' => $user->getId(), 'kind' => $event,
                        'segment' => NewYearGifts::isOwner($user) ? 'brand' : 'customer', 'occurred_at' => $this->now(),
                    ]);
                }
                return;
            }
            $id = $this->db->fetchOne("SELECT r.id FROM campaign_recipient r JOIN campaign_event e ON e.recipient_id=r.id
                WHERE r.campaign_id=? AND r.user_id=? AND e.kind='gift'", [self::CODE, $user->getId()]);
            if ($id) {
                $this->first((int) $id, $event);
            }
            // Separate from mail consent and reservation. Preserve the segment at first exposure.
            $this->db->executeStatement("INSERT INTO campaign_account_event (campaign_code,user_id,segment,kind,occurred_at)
                SELECT campaign_code,user_id,segment,?,? FROM campaign_account_event
                WHERE campaign_code=? AND user_id=? AND kind='greeting_view'", [$event, $this->now(), self::CODE, $user->getId()]);
        } catch (UniqueConstraintViolationException) {
            // Already counted in the account channel.
        } catch (\Doctrine\DBAL\Exception $e) {
            $this->logger->warning('New Year analytics unavailable', ['exception' => $e]);
        }
    }

    /** A known campaign task never falls back to email-based attribution in brand_outreach. */
    public function providerEvent(string $taskId, string $type, string $email = ''): bool
    {
        if ($taskId === '') {
            return false;
        }
        $recipient = $this->db->fetchAssociative(
            'SELECT id, segment, email_hash FROM campaign_recipient WHERE campaign_id=? AND task_id=?',
            [self::CODE, $taskId],
        );
        if (!$recipient) {
            return false;
        }
        $event = match (true) {
            (bool) preg_match('/complain|spam|abuse|unsub|optout|отписка|жалоба/u', $type) => 'unsubscribe',
            (bool) preg_match('/bounce|error|fail|undeliver|reject|drop|defer|unknown_user|not_exist|overflow|unavailable/', $type) => 'bounce',
            str_contains($type, 'deliver'), str_contains($type, 'доставлено') => 'delivered',
            default => null,
        };
        if ($event === 'unsubscribe') {
            $this->providerUnsubscribe($recipient, mb_strtolower(trim($email)));
        } elseif ($event) {
            $this->first((int) $recipient['id'], $event);
        }

        return true;
    }

    private function providerUnsubscribe(array $recipient, string $email): void
    {
        if ($email === '' || !hash_equals($recipient['email_hash'], hash('sha256', $email))) {
            return;
        }

        $this->db->transactional(function () use ($recipient, $email): void {
            // Claim and revoke atomically. Retries must not revoke a later opt-in.
            if (!$this->first((int) $recipient['id'], 'unsubscribe')) {
                return;
            }
            if ($recipient['segment'] === 'brand') {
                $this->inbox->unsubscribeEmail($email);

                return;
            }
            $subscriber = $this->em->getRepository(NewsletterSubscriber::class)->findOneBy(['email' => $email]);
            if ($subscriber?->isActive()) {
                $subscriber->unsubscribe();
                $this->em->flush();
            }
        });
    }

    public function startBot(string $token, string $chatId): void
    {
        if (!$this->active() || $chatId === '') {
            return;
        }
        try {
            $id = $this->db->fetchOne("SELECT r.id FROM campaign_recipient r JOIN campaign_event e ON e.recipient_id=r.id
                WHERE r.campaign_id=? AND r.bot_token=? AND e.kind='telegram'", [self::CODE, $token]);
            if (!$id) {
                return;
            }
            try {
                if ($this->db->executeStatement('UPDATE campaign_recipient SET telegram_hash=? WHERE id=? AND telegram_hash IS NULL',
                    [hash_hmac('sha256', $chatId, $this->secret), $id])) {
                    $this->first((int) $id, 'bot_start');
                }
            } catch (UniqueConstraintViolationException) {
                // A chat is already attributed to its first link. Never bind an account here.
            }
        } catch (\Doctrine\DBAL\Exception $e) {
            $this->logger->warning('New Year analytics unavailable', ['exception' => $e]);
        }
    }

    public function botMessage(string $chatId): void
    {
        if (!$this->active() || $chatId === '') {
            return;
        }
        try {
            $id = $this->db->fetchOne('SELECT id FROM campaign_recipient WHERE campaign_id=? AND telegram_hash=?',
                [self::CODE, hash_hmac('sha256', $chatId, $this->secret)]);
            if ($id) {
                $this->first((int) $id, 'bot_message');
            }
        } catch (\Doctrine\DBAL\Exception $e) {
            $this->logger->warning('New Year analytics unavailable', ['exception' => $e]);
        }
    }

    public function accountReport(): array
    {
        $counts = array_fill_keys(self::SEGMENTS, array_fill_keys(array_keys(self::ACCOUNT_METRICS), [24 => 0, 72 => 0, 168 => 0, 'all' => 0]));
        $sql = "SELECT e.segment, e.kind, e.occurred_at, g.occurred_at AS first_view FROM campaign_account_event e
            JOIN campaign_account_event g ON g.user_id=e.user_id AND g.campaign_code=e.campaign_code AND g.kind='greeting_view'
            WHERE e.campaign_code=?";
        foreach ($this->db->iterateAssociative($sql, [self::CODE]) as $row) {
            $this->countEvent($counts[$row['segment']], $row['kind'], $row['occurred_at'], $row['first_view']);
        }

        return $counts;
    }

    private function countEvent(array &$counts, ?string $kind, ?string $time, string $start): void
    {
        if (isset($counts[$kind])) {
            $delay = strtotime($time.' UTC') - strtotime($start.' UTC');
            foreach ([24, 72, 168, 'all'] as $window) {
                if ($window === 'all' || $delay < $window * 3600) {
                    ++$counts[$kind][$window];
                }
            }
        }
    }

    /** Cumulative windows relative to each individual handoff, UTC. */
    public function report(): array
    {
        $counts = array_fill_keys(self::SEGMENTS, array_fill_keys(array_keys(self::METRICS), [24 => 0, 72 => 0, 168 => 0, 'all' => 0]));
        $sql = 'SELECT r.id, r.segment, r.sent_at, r.reserved_at, e.kind, e.occurred_at FROM campaign_recipient r
            LEFT JOIN campaign_event e ON e.recipient_id=r.id WHERE r.campaign_id=? ORDER BY r.id';
        $previous = null;
        foreach ($this->db->iterateAssociative($sql, [self::CODE]) as $row) {
            $segment = $row['segment'];
            if ($previous !== $row['id']) {
                $previous = $row['id'];
                foreach ([24, 72, 168, 'all'] as $window) {
                    ++$counts[$segment]['reserved'][$window];
                    if ($row['sent_at']) {
                        ++$counts[$segment]['sent'][$window];
                    }
                }
            }
            $this->countEvent($counts[$segment], $row['kind'], $row['occurred_at'], $row['sent_at'] ?? $row['reserved_at']);
        }

        return $counts;
    }
}
