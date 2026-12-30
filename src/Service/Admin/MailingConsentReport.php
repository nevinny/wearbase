<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\User;
use App\Service\MailingAudience;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class MailingConsentReport
{
    // Старое поле source в форме подписки заполнялось клиентом. В отчёт выводим только известные значения.
    private const SOURCES = [
        'self_register' => 'Регистрация',
        'account' => 'Личный кабинет',
        'new_year_2027' => 'Поздравление 2027',
        'for-brands' => 'Страница для брендов',
        'footer-subscribe' => 'Подвал сайта',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private MailingAudience $audience,
        private ClockInterface $clock,
    ) {}

    public function build(): array
    {
        $accounts = array_fill_keys(['brand', 'customer'], ['total' => 0, 'verified' => 0, 'eligible' => 0]);
        $users = $this->em->createQueryBuilder()
            ->select('u', 'm', 'b')->from(User::class, 'u')
            ->leftJoin('u.brandUsers', 'm')->leftJoin('m.brand', 'b')
            ->getQuery()->getResult();
        foreach ($users as $user) {
            $segment = MailingAudience::isOwner($user) ? 'brand' : 'customer';
            ++$accounts[$segment]['total'];
            $accounts[$segment]['verified'] += (int) $user->isEmailVerified();
        }

        // Для одного адреса может быть несколько согласий. Относим его только к записи,
        // выбранной самой рассылкой, до проверки резервов конкретной кампании.
        $eligible = [];
        foreach ($this->audience->eligible() as [, $segment, $token]) {
            $eligible[$segment][$token] = true;
            ++$accounts[$segment]['eligible'];
        }

        $now = $this->clock->now();
        $cutoff = $now->modify('-24 hours')->format('Y-m-d H:i:s');
        $sources = ['brand' => [], 'customer' => []];
        foreach ($this->requests() as [$segment, $source, $row]) {
            $sources[$segment][$source] ??= array_fill_keys([
                'requests', 'sent', 'pending', 'expired', 'closed', 'confirmed', 'unsubscribed', 'eligible',
            ], 0);
            $counts = &$sources[$segment][$source];
            ++$counts['requests'];
            $counts['sent'] += (int) ($row['sent_at'] !== null);
            if ($row['confirmed_at'] !== null) {
                ++$counts['confirmed'];
                $counts['unsubscribed'] += (int) ($row['unsubscribed_at'] !== null);
            } elseif ($row['unsubscribed_at'] !== null || !$row['has_link']) {
                ++$counts['closed'];
            } else {
                $expired = $row['expires_at'] !== null
                    ? $row['expires_at'] <= $now->format('Y-m-d H:i:s')
                    : $row['timed'] && $row['requested_at'] <= $cutoff;
                ++$counts[$expired ? 'expired' : 'pending'];
            }
            $counts['eligible'] += (int) isset($eligible[$segment][$row['unsubscribe_token']]);
            unset($counts);
        }

        return compact('accounts', 'sources');
    }

    private function requests(): \Generator
    {
        $db = $this->em->getConnection();
        foreach ($db->iterateAssociative('SELECT source, requested_at, verification_sent_at AS sent_at, confirmed_at,
                unsubscribed_at, unsubscribe_token, confirmation_hash IS NOT NULL AS has_link,
                1 AS timed, NULL AS expires_at FROM brand_marketing_consent') as $row) {
            yield ['brand', self::SOURCES[$row['source']] ?? 'Прочие', $row];
        }
        foreach ($db->iterateAssociative('SELECT confirmation_sent_at AS sent_at, confirmation_expires_at AS expires_at,
                CASE WHEN marketing_consent IS NOT NULL THEN email_verified_at END AS confirmed_at,
                unsubscribed_at, unsubscribe_token, confirmation_hash IS NOT NULL AND confirmation_expires_at IS NOT NULL AS has_link
                FROM brand_report_request WHERE marketing_requested = 1 OR marketing_consent IS NOT NULL') as $row) {
            yield ['brand', 'Запрос отчёта', $row];
        }
        foreach ($db->iterateAssociative('SELECT source, COALESCE(requested_at, created_at) AS requested_at,
                verification_sent_at AS sent_at, confirmed_at, unsubscribed_at, unsubscribe_token,
                confirm_token IS NOT NULL AS has_link, consent_text IS NOT NULL AS timed, NULL AS expires_at
                FROM newsletter_subscriber') as $row) {
            yield ['customer', self::SOURCES[$row['source']] ?? 'Прочие', $row];
        }
    }
}
