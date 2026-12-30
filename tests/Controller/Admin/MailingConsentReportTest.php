<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Service\Admin\MailingConsentReport;
use App\Service\Campaign\NewYearTracking;
use App\Tests\Controller\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Entity\User as Admin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class MailingConsentReportTest extends WebTestCase
{
    use ClockSensitiveTrait;

    public function testConsentFunnelSeparatesRequestsFromAccountsAndProtectsPrivateData(): void
    {
        self::mockTime('2027-01-02 12:00:00 Europe/Moscow');
        $browser = self::createClient();
        $browser->disableReboot();
        $browser->request('GET', '/admin/clicks/mailing-consents');
        self::assertResponseRedirects();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            foreach (['brand_marketing_consent', 'brand_report_request', 'newsletter_subscriber'] as $table) {
                $db->executeStatement('DELETE FROM '.$table);
            }
            $service = $container->get(MailingConsentReport::class);
            $before = $service->build()['accounts'];
            [$owner, $brand] = UserFactory::brandOwnerWithBrand($container, 'consent-summary');
            $customer = UserFactory::withEmail($container, 'consent-summary@example.org');
            foreach ([$owner, $customer] as $user) {
                $user->setEmailVerifiedAt(new \DateTimeImmutable());
            }
            $admin = (new Admin())->setEmail('consent-summary-admin@example.org')->setRoles(['ROLE_ADMIN'])->setPassword('unused');
            $em->persist($admin);
            $em->flush();
            $container->get(NewYearTracking::class)->reserve($customer, 'customer');
            $now = '2027-01-02 12:00:00';
            $cutoff = '2027-01-01 12:00:00';
            foreach ([
                ['confirmed_at' => $now, 'unsubscribe_token' => bin2hex(random_bytes(32))],
                ['confirmation_hash' => bin2hex(random_bytes(32)), 'requested_at' => $cutoff],
                ['confirmation_hash' => bin2hex(random_bytes(32)), 'verification_sent_at' => $now],
                ['unsubscribed_at' => $now],
            ] as $values) {
                $db->insert('brand_marketing_consent', $values + [
                    'source' => 'self_register', 'email' => $owner->getEmail(), 'consent_text' => 'test', 'requested_at' => $now,
                ]);
            }
            $db->insert('brand_report_request', [
                'email' => $owner->getEmail(), 'brand_id' => $brand->getId(), 'request_day' => '2027-01-02',
                'created_at' => $now, 'placement_requested' => 0, 'marketing_requested' => 1,
                'confirmation_sent_at' => $now, 'email_verified_at' => $now, 'marketing_consent' => 'test',
                'unsubscribe_token' => bin2hex(random_bytes(32)),
            ]);
            foreach ([
                [$customer->getEmail(), 'new_year_2027', ['confirmed_at' => $now, 'verification_sent_at' => $now]],
                ['legacy@example.org', 'footer-subscribe', []],
                ['expired@example.org', 'account', ['consent_text' => 'test', 'requested_at' => $cutoff]],
                ['optout@example.org', 'unsafe@example.org', ['confirmed_at' => $now, 'unsubscribed_at' => $now]],
            ] as [$email, $source, $values]) {
                $db->insert('newsletter_subscriber', $values + [
                    'email' => $email, 'source' => $source, 'created_at' => $cutoff,
                    'confirm_token' => bin2hex(random_bytes(32)), 'unsubscribe_token' => bin2hex(random_bytes(32)),
                ]);
            }
            $em->clear();
            $report = $service->build();
            foreach ($before as $segment => $previous) {
                self::assertSame($previous['total'] + 1, $report['accounts'][$segment]['total']);
                self::assertSame($previous['verified'] + 1, $report['accounts'][$segment]['verified']);
                self::assertSame(1, $report['accounts'][$segment]['eligible']);
            }
            $brands = $report['sources']['brand'];
            self::assertSame(1, array_sum(array_column($brands, 'eligible')));
            self::assertSame(1, $brands['Запрос отчёта']['confirmed']);
            self::assertSame(4, $brands['Регистрация']['requests']);
            foreach (['sent', 'expired', 'closed', 'pending', 'confirmed'] as $metric) {
                self::assertSame(1, $brands['Регистрация'][$metric], $metric);
            }
            $customers = $report['sources']['customer'];
            self::assertSame(1, $customers['Поздравление 2027']['eligible']);
            self::assertSame(1, $customers['Личный кабинет']['expired']);
            self::assertSame(1, $customers['Подвал сайта']['pending']);
            self::assertSame(1, $customers['Прочие']['unsubscribed']);
            $browser->loginUser($admin, 'admin');
            $browser->request('GET', '/admin/clicks/mailing-consents');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', 'Подписки на рассылку');
            self::assertSelectorTextContains('body', 'Поздравление 2027');
            self::assertSelectorTextNotContains('body', $customer->getEmail());
            self::assertSelectorTextNotContains('body', 'unsafe@example.org');
        } finally {
            $db->rollBack();
        }
    }
}
