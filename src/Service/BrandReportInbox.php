<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Brand;
use App\Notification\EmailNotifier;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class BrandReportInbox
{
    public const CONSENT = 'Согласен получать по электронной почте новости и рекламные предложения WEARBASE для представителей брендов.';

    public function __construct(
        private Connection $db,
        private EmailNotifier $notifier,
        private UrlGeneratorInterface $urls,
        #[Autowire('%env(DEFAULT_URI)%')] private string $baseUrl,
    ) {}

    public function request(Brand $brand, string $email, bool $placement, bool $marketing): bool
    {
        $now = new \DateTimeImmutable();
        $identity = ['brand_id' => $brand->getId(), 'email' => $email, 'request_day' => $now->format('Y-m-d')];
        $token = bin2hex(random_bytes(32));
        $pending = [
            'confirmation_hash' => hash('sha256', $token),
            'confirmation_sent_at' => $now->format('Y-m-d H:i:s'),
            'confirmation_expires_at' => $now->modify('+24 hours')->format('Y-m-d H:i:s'),
            'marketing_requested' => (int) $marketing,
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
                    marketing_requested = :marketing_requested, unsubscribed_at = NULL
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
            'SELECT id, marketing_requested FROM brand_report_request
             WHERE confirmation_hash = ? AND brand_id = ? AND confirmation_expires_at > ? AND email_verified_at IS NULL',
            [hash('sha256', $token), $brand->getId(), date('Y-m-d H:i:s')],
        ) ?: null;
    }

    /** @return array{unsubscribeToken: ?string}|null */
    public function confirm(int $id, string $token, bool $subscribe): ?array
    {
        $now = date('Y-m-d H:i:s');

        $unsubscribeToken = $subscribe ? bin2hex(random_bytes(32)) : null;
        $changed = $this->db->executeStatement(
            'UPDATE brand_report_request SET email_verified_at = ?, confirmation_hash = NULL,
                confirmation_expires_at = NULL, marketing_consent = ?, unsubscribe_token = ?
             WHERE id = ? AND confirmation_hash = ? AND confirmation_expires_at > ?
                AND email_verified_at IS NULL' . ($subscribe ? ' AND marketing_requested = 1' : ''),
            [$now, $subscribe ? self::CONSENT : null, $unsubscribeToken,
                $id, hash('sha256', $token), $now],
        );

        return $changed === 1 ? ['unsubscribeToken' => $unsubscribeToken] : null;
    }

    public function unsubscribe(string $token): bool
    {
        $email = $this->db->fetchOne(
            'SELECT email FROM brand_report_request WHERE unsubscribe_token = ?
             UNION ALL SELECT email FROM brand_marketing_consent WHERE unsubscribe_token = ? LIMIT 1',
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
