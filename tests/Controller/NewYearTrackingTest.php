<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\Api\BrandIngestController;
use App\Entity\NewsletterSubscriber;
use App\Service\Campaign\NewYearTracking;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Entity\User as Admin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

final class NewYearTrackingTest extends WebTestCase
{
    public function testAttribution(): void
    {
        $original = Clock::get();
        $clock = new MockClock('2027-01-01 01:00:00 UTC');
        Clock::set($clock);
        try {
            $client = static::createClient();
            $client->disableReboot();
            $tracking = self::getContainer()->get(NewYearTracking::class);
            $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
            $db->beginTransaction();
            foreach (['campaign_event', 'campaign_recipient', 'campaign_account_event'] as $table) {
                $db->executeStatement('DELETE FROM '.$table);
            }
            $customer = UserFactory::withEmail(self::getContainer(), 'ny-tracking@example.org');
            $tracking->recordForUser($customer, 'wardrobe_open');
            self::assertSame(0, $tracking->accountReport()['customer']['wardrobe_open']['all']);
            $tracking->recordForUser($customer, 'greeting_view');
            $tracking->recordForUser($customer, 'greeting_view');
            $tracking->recordForUser($customer, 'wardrobe_open');
            $tracking->recordForUser($customer, 'wardrobe_open');
            self::assertSame(1, $tracking->accountReport()['customer']['greeting_view'][24]);
            self::assertSame(1, $tracking->accountReport()['customer']['wardrobe_open'][24]);
            self::assertSame(0, $tracking->report()['customer']['reserved']['all']);
            [$owner] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'ny-tracking');
            self::getContainer()->get(EntityManagerInterface::class)->refresh($owner);
            $tracking->recordForUser($owner, 'greeting_view');
            $tracking->recordForUser($owner, 'report_view');
            self::assertSame(1, $tracking->accountReport()['brand']['report_view'][24]);
            $token = $tracking->reserve($customer, 'customer');
            self::assertNotNull($token);
            self::assertNull($tracking->reserve($customer, 'brand'));
            $tracking->record($token, 'open');
            self::assertSame(0, $tracking->report()['customer']['open']['all']);
            $tracking->sent($token, 'unique-ny-task');
            self::assertFalse($tracking->providerEvent('unknown', 'external_mail.delivered'));
            $webhook = self::getContainer()->get(BrandIngestController::class);
            $event = ['trigger' => 'external_mail.delivered', 'eventId' => 'event-ny-test',
                'payload' => ['taskId' => 'unique-ny-task', 'email' => $customer->getEmail()]];
            $request = Request::create('/api/v1/email/webhook?token=fixture', 'POST',
                content: json_encode(['events' => [$event, $event]], JSON_THROW_ON_ERROR));
            $em = self::getContainer()->get(EntityManagerInterface::class);
            self::assertSame(401, $webhook->emailWebhook($tracking, $request, $em, 'wrong')->getStatusCode());
            self::assertSame(200, $webhook->emailWebhook($tracking, $request, $em, 'fixture')->getStatusCode());
            self::assertTrue($tracking->providerEvent('unique-ny-task', 'external_mail.clicked'));
            self::assertSame(0, $tracking->report()['customer']['gift']['all']);
            $clock->sleep(10);
            $client->request('GET', "/e/ny/open/$token.gif");
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('content-type', 'image/gif');
            $client->request('GET', "/e/ny/c/$token/gift", server: ['HTTP_USER_AGENT' => 'Googlebot']);
            $tracking->recordForUser($customer, 'wardrobe_open');
            self::assertSame(0, $tracking->report()['customer']['wardrobe_open']['all']);
            $client->request('GET', "/e/ny/c/$token/gift?url=https://evil.example");
            self::assertResponseRedirects();
            $url = $client->getResponse()->headers->get('Location');
            self::assertStringContainsString('utm_campaign=new_year_2027', $url);
            self::assertStringNotContainsString($token, $url);
            self::assertStringNotContainsString('evil', $url);
            $tracking->recordForUser($customer, 'wardrobe_open');
            $client->request('GET', "/e/ny/c/$token/telegram");
            self::assertResponseRedirects();
            $botToken = $tracking->recipient($token)['bot_token'];
            self::assertNotSame($token, $botToken);
            self::assertStringEndsWith('?start=ny27_'.$botToken, $client->getResponse()->headers->get('Location'));
            $tracking->startBot($botToken, '111');
            $tracking->startBot($botToken, '222');
            $tracking->botMessage('222');
            self::assertSame(0, $tracking->report()['customer']['bot_message']['all']);
            $clock->sleep(25 * 3600);
            $tracking->botMessage('111');
            $tracking->botMessage('111');
            $clock->sleep(7 * 86400);
            $tracking->recordForUser($customer, 'item_added');
            $report = $tracking->report()['customer'];
            foreach (['sent', 'delivered', 'open', 'gift', 'telegram', 'bot_start', 'wardrobe_open'] as $metric) {
                self::assertSame(1, $report[$metric][24], $metric);
            }
            self::assertSame([24 => 0, 72 => 1, 168 => 1, 'all' => 1], $report['bot_message']);
            self::assertSame([24 => 0, 72 => 0, 168 => 0, 'all' => 1], $report['item_added']);
            $clock->sleep(31 * 86400);
            $tracking->recordForUser($customer, 'bonus_used');
            self::assertSame(0, $tracking->report()['customer']['bonus_used']['all']);
            $client->request('GET', "/e/ny/c/$token/telegram");
            self::assertStringNotContainsString('start=', $client->getResponse()->headers->get('Location'));
        } finally {
            Clock::set($original);
            if (isset($db) && $db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    public function testProviderOptOutValidatesEmailAndNeverRevokesRenewedConsent(): void
    {
        self::createClient();
        $container = self::getContainer();
        $tracking = $container->get(NewYearTracking::class);
        $em = $container->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            $customer = UserFactory::withEmail($container, 'ny-client-consent@example.org');
            $owner = UserFactory::withEmail($container, 'ny-brand-consent@example.org');
            $subscriber = (new NewsletterSubscriber())->setEmail($customer->getEmail())->confirm();
            $em->persist($subscriber);
            $em->flush();
            $consent = [
                'email' => $owner->getEmail(), 'source' => 'test', 'consent_text' => 'test',
                'confirmed_at' => '2026-12-01', 'requested_at' => '2026-12-01',
            ];
            $db->insert('brand_marketing_consent', $consent + ['unsubscribe_token' => bin2hex(random_bytes(32))]);
            $tracking->sent($tracking->reserve($customer, 'customer'), 'ny-client-task');
            $tracking->sent($tracking->reserve($owner, 'brand'), 'ny-owner-task');
            $before = $tracking->report()['brand']['bounce']['all'];
            self::assertTrue($tracking->providerEvent('ny-owner-task', 'external_mail.error'));
            self::assertTrue($tracking->providerEvent('ny-owner-task', 'external_mail.hard_bounced'));
            self::assertSame($before + 1, $tracking->report()['brand']['bounce']['all']);
            $active = fn () => (int) $db->fetchOne(
                'SELECT COUNT(*) FROM brand_marketing_consent WHERE email=? AND unsubscribed_at IS NULL', [$owner->getEmail()],
            );
            $webhook = $container->get(BrandIngestController::class);
            $deliver = function (string $email, string $ownerEmail) use ($webhook, $tracking, $em): void {
                $events = [
                    ['trigger' => 'external_mail.complaint', 'payload' => ['taskId' => 'ny-owner-task', 'email' => $ownerEmail]],
                    ['trigger' => 'external_mail.unsubscribe', 'payload' => ['taskId' => 'ny-client-task', 'email' => $email]],
                ];
                $request = Request::create('/api/v1/email/webhook?token=fixture', 'POST',
                    content: json_encode(['events' => $events], JSON_THROW_ON_ERROR));
                self::assertSame(200, $webhook->emailWebhook($tracking, $request, $em, 'fixture')->getStatusCode());
            };
            $deliver($owner->getEmail(), $customer->getEmail());
            self::assertTrue($subscriber->isActive());
            self::assertSame(1, $active());
            $deliver(strtoupper($customer->getEmail()), $owner->getEmail());
            $em->refresh($subscriber);
            self::assertFalse($subscriber->isActive());
            self::assertSame(0, $active());
            $subscriber->restartOptIn()->confirm();
            $em->flush();
            $db->insert('brand_marketing_consent', $consent + ['unsubscribe_token' => bin2hex(random_bytes(32))]);
            $deliver($customer->getEmail(), $owner->getEmail());
            $em->refresh($subscriber);
            self::assertTrue($subscriber->isActive());
            self::assertSame(1, $active());
        } finally {
            $db->rollBack();
        }
    }

    public function testAdminReport(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin/clicks/new-year-2027');
        self::assertResponseRedirects();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $admin = (new Admin())->setEmail('ny-admin@example.org')->setRoles(['ROLE_ADMIN'])->setPassword('unused');
        $em->persist($admin);
        $em->flush();
        $client->loginUser($admin, 'admin');
        $client->request('GET', '/admin/clicks/new-year-2027');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Владельцы брендов');
        self::assertSelectorTextContains('body', 'Покупатели');
    }
}
