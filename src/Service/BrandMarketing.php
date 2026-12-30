<?php

declare(strict_types=1);

namespace App\Service;

use App\Notification\EmailNotifier;
use App\Repository\BrandOutreachRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class BrandMarketing
{
    public function __construct(
        private Connection $db,
        private BrandOutreachRepository $outreach,
        private EmailNotifier $notifier,
        private UrlGeneratorInterface $urls,
        private RateLimiterFactory $brandReportLimiter,
        #[Autowire('%env(DEFAULT_URI)%')] private string $baseUrl,
    ) {}

    public function canSendAdvertising(string $email): bool
    {
        $email = strtolower(trim($email));

        return $this->advertisingToken($email) !== null;
    }

    public function advertisingToken(string $email): ?string
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $this->outreach->isSuppressed($email)) {
            return null;
        }

        return $this->db->fetchOne(
                'SELECT unsubscribe_token FROM brand_marketing_consent WHERE email = ? AND confirmed_at IS NOT NULL
                    AND unsubscribed_at IS NULL AND unsubscribe_token IS NOT NULL
                 UNION ALL SELECT unsubscribe_token FROM brand_report_request WHERE email = ? AND email_verified_at IS NOT NULL
                    AND marketing_consent IS NOT NULL AND unsubscribed_at IS NULL AND unsubscribe_token IS NOT NULL LIMIT 1',
                [$email, $email],
            ) ?: null;
    }

    public function request(string $email, string $source, ?string $ip): bool
    {
        $email = strtolower(trim($email));
        $now = new \DateTimeImmutable();
        if (!$this->brandReportLimiter->create('marketing-ip-' . $ip)->consume()->isAccepted()
            || !$this->brandReportLimiter->create('marketing-' . hash('sha256', $email))->consume()->isAccepted()
            || $this->db->fetchOne(
                'SELECT 1 FROM brand_marketing_consent WHERE email = ? AND unsubscribed_at IS NULL
                    AND (confirmed_at IS NOT NULL OR requested_at > ?)
                 UNION ALL SELECT 1 FROM brand_report_request WHERE email = ? AND unsubscribed_at IS NULL
                    AND marketing_consent IS NOT NULL AND email_verified_at IS NOT NULL LIMIT 1',
                [$email, $now->modify('-1 minute')->format('Y-m-d H:i:s'), $email],
            )) {
            return true;
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $this->recordRequest($email, $source, $hash);
        $path = $this->urls->generate('brand_marketing_confirm', ['token' => $token]);
        $sent = $this->notifier->send($email, 'Подтвердите подписку для брендов WEARBASE', 'brand_marketing_confirm', [
            'confirmUrl' => rtrim($this->baseUrl, '/') . $path,
        ]);
        if ($sent) {
            $this->db->update('brand_marketing_consent', ['verification_sent_at' => date('Y-m-d H:i:s')], ['confirmation_hash' => $hash]);
        } else {
            $this->db->delete('brand_marketing_consent', ['confirmation_hash' => $hash]);
        }

        return $sent;
    }

    public function recordRequest(string $email, string $source, string $hash, bool $sent = false): void
    {
        $this->db->insert('brand_marketing_consent', [
            'email' => $email,
            'source' => $source,
            'requested_at' => date('Y-m-d H:i:s'),
            'consent_text' => BrandReportInbox::CONSENT,
            'confirmation_hash' => $hash,
            'verification_sent_at' => $sent ? date('Y-m-d H:i:s') : null,
        ]);
    }

    public function pendingConsent(string $token): ?string
    {
        return $this->db->fetchOne(
            'SELECT consent_text FROM brand_marketing_consent WHERE confirmation_hash = ? AND requested_at > ?
                AND confirmed_at IS NULL AND unsubscribed_at IS NULL',
            [hash('sha256', $token), (new \DateTimeImmutable('-24 hours'))->format('Y-m-d H:i:s')],
        ) ?: null;
    }

    public function confirm(string $token): ?string
    {
        $unsubscribe = bin2hex(random_bytes(32));
        $changed = $this->db->executeStatement(
            'UPDATE brand_marketing_consent SET confirmed_at = ?, unsubscribe_token = ?, confirmation_hash = NULL
             WHERE confirmation_hash = ? AND requested_at > ? AND confirmed_at IS NULL AND unsubscribed_at IS NULL',
            [date('Y-m-d H:i:s'), $unsubscribe, hash('sha256', $token), (new \DateTimeImmutable('-24 hours'))->format('Y-m-d H:i:s')],
        );

        return $changed === 1 ? $unsubscribe : null;
    }
}
