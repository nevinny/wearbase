<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Brand;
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
        private UrlGeneratorInterface $urls,
        #[Autowire('%env(DEFAULT_URI)%')] private string $baseUrl,
    ) {}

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
    public function sendReport(int $requestId, Brand $brand, string $email, string $purpose, string $subject, string $html): bool
    {
        if (!in_array($purpose, [self::ONE_OFF, self::RECURRING], true) || trim($html) === '') {
            return false;
        }
        $email = strtolower(trim($email));

        return $this->db->transactional(function () use ($requestId, $brand, $email, $purpose, $subject, $html): bool {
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
            if ($purpose === self::RECURRING) {
                $token = $this->db->fetchOne(
                    'SELECT recurring_token FROM brand_report_request WHERE id = ? AND recurring_confirmed_at IS NOT NULL
                     AND recurring_unsubscribed_at IS NULL AND recurring_requested = 1', [$requestId],
                );
                if (!$token) {
                    return false;
                }
                $url = rtrim($this->baseUrl, '/') . $this->urls->generate('brand_recurring_unsubscribe', ['token' => $token]);
                $html .= '<p><a href="'.htmlspecialchars($url, ENT_QUOTES).'">Отключить регулярные отчёты</a></p>';
            } elseif (!$this->db->executeStatement(
                'UPDATE brand_report_request SET report_sent_at = ? WHERE id = ? AND report_sent_at IS NULL',
                [date('Y-m-d H:i:s'), $requestId],
            )) {
                return false;
            }

            $sent = $this->notifier->sendHtml($email, '', $subject, $html);
            if (!$sent && $purpose === self::ONE_OFF) {
                $this->db->update('brand_report_request', ['report_sent_at' => null], ['id' => $requestId]);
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

        return true;
    }
}
