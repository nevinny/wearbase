<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\NewsletterSubscriber;
use App\Entity\User;
use App\Notification\EmailNotifier;
use App\Repository\BrandOutreachRepository;
use App\Repository\NewsletterSubscriberRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final readonly class MailingPreferences
{
    public const CUSTOMER_CONSENT = 'Согласен получать по электронной почте новости WEARBASE, скидки и рекламные предложения брендов.';

    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private BrandMarketing $brands,
        private BrandReportInbox $inbox,
        private NewsletterSubscriberRepository $newsletter,
        private BrandOutreachRepository $outreach,
        private EmailNotifier $notifier,
        private RateLimiterFactory $brandReportLimiter,
    ) {}

    private function email(User $user): string
    {
        return mb_strtolower(trim((string) $user->getEmail()));
    }

    private function consent(bool $brand): string
    {
        return $brand ? BrandReportInbox::CONSENT : self::CUSTOMER_CONSENT;
    }

    /** The address verification token must never work on a standalone subscription route. */
    private function binding(User $user, string $token): string
    {
        return 'mailing:'.$user->getId().':'.$this->email($user).':'.$token;
    }

    public function view(User $user): ?array
    {
        if (!MailingAudience::eligibleProfile($user)) {
            return null;
        }
        $email = $this->email($user);
        $brand = MailingAudience::isOwner($user);
        $verified = $user->isEmailVerified();
        $state = 'inactive';
        if ($this->outreach->isSuppressed($email)) {
            $state = 'blocked';
        } elseif ($verified && $this->subscribed($email, $brand)) {
            $state = 'active';
        } elseif ($row = $this->boundRequest($user, $brand)) {
            $state = $this->fresh($row) ? 'pending' : 'expired';
        } elseif ($verified) {
            $state = $this->previousState($email, $brand);
        }

        return [
            'state' => $state, 'verified' => $verified,
            'segment' => $brand ? 'brand' : 'customer', 'consent' => $this->consent($brand),
        ];
    }

    private function subscribed(string $email, bool $brand): bool
    {
        return $brand ? $this->brands->canSendAdvertising($email) : (bool) $this->newsletter->findOneBy(['email' => $email])?->isActive();
    }

    private function previousState(string $email, bool $brand): string
    {
        $row = $this->db->fetchAssociative($brand
            ? 'SELECT requested_at, unsubscribed_at FROM brand_marketing_consent WHERE email=? ORDER BY id DESC LIMIT 1'
            : 'SELECT requested_at, unsubscribed_at FROM newsletter_subscriber WHERE email=?', [$email]);
        if (!$row) {
            return 'inactive';
        }
        if ($row['unsubscribed_at']) {
            return 'unsubscribed';
        }

        return $brand && !$this->fresh($row) ? 'expired' : 'pending';
    }

    private function fresh(array $row): bool
    {
        return $row['requested_at'] > (new \DateTimeImmutable('-24 hours'))->format('Y-m-d H:i:s');
    }

    private function boundRequest(User $user, bool $brand): ?array
    {
        $token = $user->getEmailVerificationToken();
        if (!$token || $user->isEmailVerified()) {
            return null;
        }
        $query = $brand
            ? 'SELECT source, consent_text, requested_at FROM brand_marketing_consent WHERE email=? AND confirmation_hash=?'
            : 'SELECT source, consent_text, requested_at FROM newsletter_subscriber WHERE email=? AND confirm_token=?';

        return $this->db->fetchAssociative($query.' AND confirmed_at IS NULL AND unsubscribed_at IS NULL',
            [$this->email($user), hash('sha256', $this->binding($user, $token))]) ?: null;
    }

    public function change(User $user, string $action, string $source): string
    {
        $view = $this->view($user);
        if (!$view) {
            return 'blocked';
        }
        $brand = $view['segment'] === 'brand';
        $email = $this->email($user);
        if ($action === 'unsubscribe') {
            if (!$user->isEmailVerified()) {
                $this->finish($user, false);
            } elseif ($brand) {
                $this->inbox->unsubscribeEmail($email);
            } else {
                $this->newsletter->findOneBy(['email' => $email])?->unsubscribe();
                $this->em->flush();
            }

            return 'unsubscribed';
        }
        if ($action !== 'subscribe' || $view['state'] === 'blocked') {
            return 'blocked';
        }
        if ($view['state'] === 'active') {
            return 'active';
        }
        if (!$this->brandReportLimiter->create('opt-in-'.$user->getId())->consume()->isAccepted()) {
            return 'limited';
        }
        if (!$user->isEmailVerified()) {
            return $this->sendVerification($user, $brand, $source) ? 'pending' : 'failed';
        }

        // A signed-in owner of a verified address explicitly opted in in the dashboard.
        return $this->db->transactional(function () use ($user, $brand, $source): string {
            $key = bin2hex(random_bytes(32));
            $this->record($user, $brand, $source, $key, false);

            return $this->activate($user, $brand, $key) ? 'active' : 'failed';
        });
    }

    public function resend(User $user): bool
    {
        $brand = MailingAudience::isOwner($user);
        $row = $this->boundRequest($user, $brand);

        return $this->sendVerification($user, $row && $this->fresh($row) ? $brand : null, $row['source'] ?? 'account');
    }

    /** null means address verification only. A failed resend keeps the previous link usable. */
    public function sendVerification(User $user, ?bool $brand, string $source): bool
    {
        $email = $this->email($user);
        if ($brand !== null && (!MailingAudience::eligibleProfile($user) || $this->outreach->isSuppressed($email) || $this->subscribed($email, $brand))) {
            $brand = null;
        }
        $token = bin2hex(random_bytes(32));
        $sent = $this->notifier->send($user, 'Подтвердите email — WEARBASE', 'verify_email', [
            'token' => $token, 'marketingConsent' => $brand === null ? null : $this->consent($brand),
        ]);
        if (!$sent && $user->getEmailVerificationToken()) {
            return false;
        }
        $this->em->wrapInTransaction(function () use ($user, $brand, $token, $source, $sent): void {
            if ($brand !== null) {
                $this->record($user, $brand, $source, $this->binding($user, $token), $sent);
            }
            $user->setEmailVerificationToken($token);
        });

        return $sent;
    }

    private function record(User $user, bool $brand, string $source, string $key, bool $sent): void
    {
        $email = $this->email($user);
        $hash = hash('sha256', $key);
        if ($brand) {
            $old = $user->getEmailVerificationToken();
            if ($old && $this->db->executeStatement(
                'UPDATE brand_marketing_consent SET confirmation_hash=?, requested_at=?, verification_sent_at=?, consent_text=?
                 WHERE email=? AND confirmation_hash=? AND confirmed_at IS NULL AND unsubscribed_at IS NULL',
                [$hash, date('Y-m-d H:i:s'), $sent ? date('Y-m-d H:i:s') : null, BrandReportInbox::CONSENT, $email, hash('sha256', $this->binding($user, $old))],
            )) {
                return;
            }
            $this->brands->recordRequest($email, $source, $hash, $sent);

            return;
        }
        $subscriber = $this->newsletter->findOneBy(['email' => $email]);
        if (!$subscriber) {
            $subscriber = (new NewsletterSubscriber())->setEmail($email);
            $this->em->persist($subscriber);
        }
        $subscriber->restartOptIn($source, self::CUSTOMER_CONSENT, $hash);
        if ($sent) {
            $subscriber->markVerificationSent();
        }
        $this->em->flush();
    }

    public function pendingConsent(User $user): ?string
    {
        if (!MailingAudience::eligibleProfile($user) || $this->outreach->isSuppressed($this->email($user))) {
            return null;
        }
        $row = $this->boundRequest($user, MailingAudience::isOwner($user));

        return $row && $this->fresh($row) ? $row['consent_text'] : null;
    }

    public function finish(User $user, bool $accept): bool
    {
        $brand = MailingAudience::isOwner($user);
        $key = $this->binding($user, (string) $user->getEmailVerificationToken());
        if ($accept && $this->pendingConsent($user)) {
            return $this->activate($user, $brand, $key);
        }
        $sql = $brand
            ? 'UPDATE brand_marketing_consent SET unsubscribed_at=? WHERE email=? AND confirmation_hash=?'
            : 'UPDATE newsletter_subscriber SET unsubscribed_at=? WHERE email=? AND confirm_token=?';
        $this->db->executeStatement($sql.' AND confirmed_at IS NULL AND unsubscribed_at IS NULL',
            [date('Y-m-d H:i:s'), $this->email($user), hash('sha256', $key)]);

        return false;
    }

    private function activate(User $user, bool $brand, string $key): bool
    {
        if ($brand) {
            return $this->brands->confirm($key) !== null;
        }
        $subscriber = $this->newsletter->findOneBy(['email' => $this->email($user)]);
        if (!$subscriber || !hash_equals($subscriber->getConfirmToken(), hash('sha256', $key)) || $subscriber->getUnsubscribedAt()) {
            return false;
        }
        $subscriber->confirm();
        $this->em->flush();

        return true;
    }
}
