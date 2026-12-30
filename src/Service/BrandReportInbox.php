<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Brand;
use App\Entity\BrandUser;
use App\Repository\BrandUserRepository;
use App\Notification\EmailNotifier;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class BrandReportInbox
{
    public const ONE_OFF = 'report';
    public const RECURRING = 'recurring';
    public const CONSENT = 'Согласен получать по электронной почте новости и рекламные предложения WEARBASE для представителей брендов.';

    public function __construct(
        private Connection $db,
        private BrandUserRepository $members,
        private EmailNotifier $notifier,
        private BrandMarketing $marketing,
        #[Autowire('%env(int:BRAND_FIRST_REPORT_DAY)%')] public int $firstDay,
        #[Autowire('%env(int:BRAND_FOLLOWUP_REPORT_DAY)%')] public int $followupDay,
        private UrlGeneratorInterface $urls,
        #[Autowire('%env(DEFAULT_URI)%')] private string $baseUrl,
    ) {}

    public function publicationPreferences(BrandUser $member): ?array
    {
        return $this->db->fetchAssociative(
            'SELECT * FROM brand_report_request WHERE publication_member_id=? AND brand_id=? AND email=?',
            [$member->getId(), $member->getBrand()->getId(), strtolower($member->getUser()->getEmail())],
        ) ?: null;
    }

    public function configurePublication(BrandUser $member, bool $first, bool $followup): void
    {
        if (!$this->members->canManage($member, true) || !$member->getUser()->isEmailVerified()) {
            throw new \DomainException('Подтвердите почту и полномочия представителя');
        }
        $email = strtolower($member->getUser()->getEmail());
        $brand = $member->getBrand();
        $now = new \DateTimeImmutable();
        $stamp = $now->format('Y-m-d H:i:s');
        $row = $this->publicationPreferences($member);
        $identity = ['brand_id' => $brand->getId(), 'email' => $email, 'request_day' => $now->format('Y-m-d')];
        if (!$row) {
            if (!$first && !$followup) {
                return;
            }
            $row = $this->db->fetchAssociative(
                'SELECT * FROM brand_report_request WHERE brand_id=? AND email=? AND request_day=?',
                array_values($identity),
            );
            if ($row && (!$row['email_verified_at'] || $row['publication_member_id'])) {
                throw new \DomainException('Сначала завершите текущий запрос отчёта.');
            }
        }
        $changes = [
            'publication_member_id' => $member->getId(),
            'publication_requested_at' => $first ? ($row['publication_requested_at'] ?? $stamp) : null,
        ];
        if ($followup && (empty($row['recurring_confirmed_at']) || !empty($row['recurring_unsubscribed_at']))) {
            $changes += ['recurring_requested' => 1, 'recurring_confirmed_at' => $stamp,
                'recurring_unsubscribed_at' => null, 'recurring_token' => bin2hex(random_bytes(32))];
        } elseif (!$followup && !empty($row['recurring_requested'])) {
            $changes += ['recurring_requested' => 0, 'recurring_unsubscribed_at' => $stamp];
        }
        if ($row) {
            $this->db->update('brand_report_request', $changes, ['id' => $row['id']]);
        } else {
            $this->db->insert('brand_report_request', $identity + $changes + [
                'created_at' => $stamp, 'email_verified_at' => $stamp, 'placement_requested' => 0,
            ]);
        }
    }

    public function publicationRequests(): iterable
    {
        return $this->db->iterateAssociative(
            "SELECT r.*, b.published_at FROM brand_report_request r JOIN brand b ON b.id=r.brand_id
             WHERE r.publication_member_id IS NOT NULL AND r.email_verified_at IS NOT NULL
             AND b.published_at IS NOT NULL AND b.status='active' AND b.closed_at IS NULL AND b.merged_into_id IS NULL
             AND ((r.publication_requested_at IS NOT NULL AND r.publication_sent_at IS NULL)
                OR (r.recurring_confirmed_at IS NOT NULL AND r.recurring_unsubscribed_at IS NULL
                    AND r.recurring_requested=1 AND r.recurring_sent_at IS NULL))"
        );
    }

    public function request(Brand $brand, string $email, bool $placement, bool $marketing, bool $recurring = false): bool
    {
        $email = strtolower(trim($email));
        $now = new \DateTimeImmutable();
        $identity = ['brand_id' => $brand->getId(), 'email' => $email, 'request_day' => $now->format('Y-m-d')];
        $token = bin2hex(random_bytes(32));
        $pending = [
            'confirmation_hash' => hash('sha256', $token),
            'confirmation_sent_at' => $now->format('Y-m-d H:i:s'),
            'confirmation_expires_at' => $now->modify('+24 hours')->format('Y-m-d H:i:s'),
            'marketing_requested' => (int) $marketing,
            'recurring_requested' => (int) $recurring,
        ];
        try {
            $this->db->insert('brand_report_request', $identity + $pending + [
                'created_at' => $pending['confirmation_sent_at'],
                'placement_requested' => (int) $placement,
            ]);
        } catch (UniqueConstraintViolationException) {
            if ($placement) {
                $this->db->update('brand_report_request', ['placement_requested' => 1], $identity + ['email_verified_at' => null]);
            }

            // Одна активная ссылка на запрос. Повтор не меняет подтверждённое согласие.
            $changed = $this->db->executeStatement(
                'UPDATE brand_report_request SET confirmation_hash = :confirmation_hash,
                    confirmation_sent_at = :confirmation_sent_at, confirmation_expires_at = :confirmation_expires_at,
                    marketing_requested = :marketing_requested, unsubscribed_at = NULL,
                    recurring_requested = :recurring_requested, recurring_unsubscribed_at = NULL
                 WHERE brand_id = :brand_id AND email = :email AND request_day = :request_day
                    AND email_verified_at IS NULL AND (confirmation_sent_at IS NULL OR confirmation_sent_at <= :cutoff)',
                $identity + $pending + ['cutoff' => $now->modify('-1 minute')->format('Y-m-d H:i:s')],
            );
            if (!$changed) {
                return true;
            }
        }

        $path = $this->urls->generate('brand_report_confirm', ['slug' => $brand->getSlug(), 'token' => $token]);
        $sent = $this->notifier->send($email, 'Подтвердите почту для отчёта WEARBASE', 'brand_report_confirm', [
            'brand' => $brand,
            'marketingRequested' => $marketing,
            'recurringRequested' => $recurring,
            'confirmUrl' => rtrim($this->baseUrl, '/') . $path,
        ]);
        if (!$sent) {
            $this->db->update('brand_report_request', [
                'confirmation_hash' => null, 'confirmation_sent_at' => null, 'confirmation_expires_at' => null,
            ], ['confirmation_hash' => $pending['confirmation_hash']]);
        }

        return $sent;
    }

    public function pending(Brand $brand, string $token): ?array
    {
        return $this->db->fetchAssociative(
            'SELECT id, marketing_requested, recurring_requested FROM brand_report_request
             WHERE confirmation_hash = ? AND brand_id = ? AND confirmation_expires_at > ? AND email_verified_at IS NULL',
            [hash('sha256', $token), $brand->getId(), date('Y-m-d H:i:s')],
        ) ?: null;
    }

    /** @return array{unsubscribeToken: ?string, recurringToken: ?string}|null */
    public function confirm(int $id, string $token, bool $subscribe, bool $recurring = false): ?array
    {
        $now = date('Y-m-d H:i:s');

        $recurringToken = $recurring ? bin2hex(random_bytes(32)) : null;
        $unsubscribeToken = $subscribe ? bin2hex(random_bytes(32)) : null;
        $changed = $this->db->executeStatement(
            'UPDATE brand_report_request SET email_verified_at = ?, confirmation_hash = NULL,
                confirmation_expires_at = NULL, marketing_consent = ?, unsubscribe_token = ?,
                recurring_confirmed_at = ?, recurring_token = ?
             WHERE id = ? AND confirmation_hash = ? AND confirmation_expires_at > ?
                AND email_verified_at IS NULL' . ($subscribe ? ' AND marketing_requested = 1 AND unsubscribed_at IS NULL' : '')
                . ($recurring ? ' AND recurring_requested = 1 AND recurring_unsubscribed_at IS NULL' : ''),
            [$now, $subscribe ? self::CONSENT : null, $unsubscribeToken, $recurring ? $now : null, $recurringToken,
                $id, hash('sha256', $token), $now],
        );

        return $changed === 1 ? compact('unsubscribeToken', 'recurringToken') : null;
    }

    public function unsubscribeRecurring(string $token): bool
    {
        $request = $this->db->fetchAssociative(
            'SELECT brand_id, email FROM brand_report_request WHERE recurring_token = ? AND recurring_unsubscribed_at IS NULL',
            [$token],
        );

        return $request && $this->db->executeStatement(
            'UPDATE brand_report_request SET recurring_unsubscribed_at = ?, recurring_requested = 0
             WHERE brand_id = ? AND email = ? AND recurring_requested = 1 AND recurring_unsubscribed_at IS NULL',
            [date('Y-m-d H:i:s'), $request['brand_id'], $request['email']],
        ) > 0;
    }

    /** Проверяем адрес, действующие полномочия и конкретный запрос в момент доставки. */
    public function sendReport(int $requestId, Brand $brand, string $email, string $purpose, string $subject, string $html, bool $publication = false): bool
    {
        if (!in_array($purpose, [self::ONE_OFF, self::RECURRING], true) || trim($html) === '') {
            return false;
        }
        $email = strtolower(trim($email));

        return $this->db->transactional(function () use ($requestId, $brand, $email, $purpose, $subject, $html, $publication): bool {
            $row = $this->db->fetchAssociative(
                'SELECT r.*, bu.id AS membership_id FROM brand_report_request r
                 JOIN brand b ON b.id = r.brand_id
                 JOIN client c ON LOWER(c.email) = r.email
                 JOIN brand_user bu ON bu.brand_id = r.brand_id AND bu.user_id = c.id
                 WHERE r.id = ? AND r.brand_id = ? AND r.email = ? AND r.email_verified_at IS NOT NULL
                   AND bu.accepted_at IS NOT NULL AND c.status = ? AND b.status = ? AND b.merged_into_id IS NULL',
                [$requestId, $brand->getId(), $email, 'active', 'active'],
            );
            if (!$row || !$this->members->canManage($this->members->find($row['membership_id']), true)) {
                return false;
            }
            if ($publication && ((int) $row['publication_member_id'] !== (int) $row['membership_id']
                || !$this->members->find($row['membership_id'])->getUser()->isEmailVerified())) {
                return false;
            }
            $sentColumn = $publication ? 'publication_sent_at' : 'report_sent_at';
            if ($purpose === self::RECURRING) {
                $sentColumn = $publication ? 'recurring_sent_at' : null;
                $token = $this->db->fetchOne(
                    'SELECT recurring_token FROM brand_report_request WHERE id = ? AND recurring_confirmed_at IS NOT NULL
                     AND recurring_unsubscribed_at IS NULL AND recurring_requested = 1', [$requestId],
                );
                if (!$token) {
                    return false;
                }
                $url = rtrim($this->baseUrl, '/') . $this->urls->generate('brand_recurring_unsubscribe', ['token' => $token]);
                $html .= '<p><a href="'.htmlspecialchars($url, ENT_QUOTES).'">Отключить регулярные отчёты</a></p>';
            }
            $guard = match ($sentColumn) {
                'publication_sent_at' => ' AND publication_requested_at IS NOT NULL',
                'recurring_sent_at' => ' AND recurring_requested=1 AND recurring_unsubscribed_at IS NULL',
                default => '',
            };
            if ($sentColumn && !$this->db->executeStatement(
                "UPDATE brand_report_request SET $sentColumn = ? WHERE id = ? AND $sentColumn IS NULL" . $guard,
                [date('Y-m-d H:i:s'), $requestId],
            )) {
                return false;
            }

            if ($publication && ($token = $this->marketing->advertisingToken($email))) {
                $offer = $this->urls->generate('landing_for_brands_placement', ['_locale' => 'ru'], UrlGeneratorInterface::ABSOLUTE_URL);
                $stop = $this->urls->generate('brand_report_unsubscribe', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);
                $html .= '<p><a href="'.htmlspecialchars($offer).'">Условия платного размещения</a> · <a href="'.htmlspecialchars($stop).'">Отписаться от предложений</a></p>';
            }
            $sent = $this->notifier->sendHtml($email, '', $subject, $html);
            // После пропуска обоих сроков одно письмо содержит актуальную сводку для обоих запросов.
            if ($sent && $publication && $purpose === self::RECURRING && $row['publication_requested_at'] && !$row['publication_sent_at']) {
                $this->db->executeStatement(
                    'UPDATE brand_report_request SET publication_sent_at = recurring_sent_at
                     WHERE id = ? AND publication_requested_at = ? AND publication_sent_at IS NULL',
                    [$requestId, $row['publication_requested_at']],
                );
            }
            if (!$sent && $sentColumn) {
                $this->db->update('brand_report_request', [$sentColumn => null], ['id' => $requestId]);
            }

            return $sent;
        });
    }

    public function unsubscribe(string $token): bool
    {
        $email = $this->db->fetchOne(
            'SELECT email FROM brand_report_request WHERE unsubscribe_token = ? AND unsubscribed_at IS NULL
             UNION ALL SELECT email FROM brand_marketing_consent WHERE unsubscribe_token = ? AND unsubscribed_at IS NULL LIMIT 1',
            [$token, $token],
        );
        if (!$email) {
            return false;
        }

        $this->unsubscribeEmail($email);

        return true;
    }

    public function unsubscribeEmail(string $email): void
    {
        // Отзываем согласие по адресу сразу для всех карточек, включая ещё открытые приглашения.
        $this->db->transactional(function () use ($email): void {
            $now = date('Y-m-d H:i:s');
            $this->db->executeStatement(
                'UPDATE brand_marketing_consent SET unsubscribed_at = ?, confirmation_hash = NULL
                 WHERE email = ? AND unsubscribed_at IS NULL',
                [$now, $email],
            );
            $this->db->executeStatement(
                'UPDATE brand_report_request SET unsubscribed_at = ?, marketing_requested = CASE WHEN email_verified_at IS NULL THEN 0 ELSE marketing_requested END
                 WHERE email = ? AND (marketing_consent IS NOT NULL OR (email_verified_at IS NULL AND marketing_requested = 1))
                   AND unsubscribed_at IS NULL',
                [$now, $email],
            );
        });
    }
}
