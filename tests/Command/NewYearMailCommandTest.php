<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\NewYearMailCommand;
use App\Entity\NewsletterSubscriber;
use App\Notification\EmailNotifier;
use App\Service\Campaign\NewYearAudience;
use App\Service\Campaign\NewYearGifts;
use App\Service\Campaign\NewYearMail;
use App\Service\Campaign\NewYearTracking;
use App\Tests\Controller\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Twig\Environment;

final class NewYearMailCommandTest extends WebTestCase
{
    public function testConsentDeliveryAndOneClickUnsubscribe(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            [$owner, $brand] = UserFactory::brandOwnerWithBrand($container, 'ny27-mail');
            $owner->setEmailVerifiedAt(new \DateTimeImmutable());
            $db->insert('brand_marketing_consent', [
                'email' => $owner->getEmail(), 'source' => 'test', 'consent_text' => 'test',
                'confirmed_at' => '2026-12-01', 'requested_at' => '2026-12-01', 'unsubscribe_token' => bin2hex(random_bytes(32)),
            ]);
            foreach (['ok', 'no', 'unverified', 'out', 'bounced'] as $case) {
                $email = "ny27-$case@example.org";
                $user = UserFactory::withEmail($container, $email);
                if ($case !== 'unverified') {
                    $user->setEmailVerifiedAt(new \DateTimeImmutable());
                }
                $subscription = (new NewsletterSubscriber())->setEmail($email);
                if ($case !== 'no') {
                    $subscription->confirm();
                }
                if ($case === 'out') {
                    $subscription->unsubscribe();
                }
                $em->persist($subscription);
            }
            $db->insert('brand_outreach', [
                'brand_id' => $brand->getId(), 'send_token' => bin2hex(random_bytes(16)),
                'email' => 'ny27-bounced@example.org', 'bounced_at' => '2026-12-02',
            ]);
            $em->flush();
            $em->clear();
            $requests = [];
            $client = new MockHttpClient(function ($method, $url, $options) use (&$requests) {
                $requests[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);

                if (count($requests) === 3) {
                    return new MockResponse('{}', ['http_code' => 201]);
                }

                return new MockResponse(json_encode(['uuid' => 'task-'.count($requests)]), ['http_code' => 201]);
            });
            $mail = new NewYearMail($container->get(Environment::class), $container->get('router'),
                $container->get(EmailNotifier::class), $client, 'https://wearbase.ru', 'support@example.org', 'mock', 'test_ig', 'test_bot');
            $clock = new MockClock('2026-12-30 23:59:50 Europe/Moscow');
            $command = new CommandTester(new NewYearMailCommand(
                $container->get(NewYearAudience::class), $mail, $container->get(NewYearTracking::class),
                new NewYearGifts($clock, $container->get(NewYearTracking::class)), $container->getParameter('kernel.project_dir'),
            ));
            $send = ['--send' => true, '--confirm' => NewYearTracking::CODE];
            self::assertSame(2, $command->execute($send));
            $clock->sleep(20);
            self::assertSame(2, $command->execute(['--send' => true]));
            self::assertSame(2, $command->execute($send + ['--dry-run' => true]));
            self::assertSame(0, $command->execute([]));
            self::assertStringContainsString('DRY RUN brand=1 customer=1', $command->getDisplay());
            self::assertSame([], $requests);
            self::assertSame(0, $command->execute($send), $command->getDisplay());
            self::assertSame(0, $command->execute($send));
            self::assertCount(2, $requests);
            foreach ($requests as $index => $payload) {
                $letter = $payload['mail'];
                self::assertSame($index ? 'ny27-ok@example.org' : $owner->getEmail(), $letter['to']['email']);
                self::assertStringContainsString('@test_ig', $letter['html']);
                self::assertStringContainsString('@test_bot', $letter['text']);
                self::assertSame('List-Unsubscribe=One-Click', $letter['headers']['List-Unsubscribe-Post']);
                $token = $db->fetchOne('SELECT token FROM campaign_recipient WHERE task_id = ?', ['task-'.($index + 1)]);
                self::assertSame(NewYearTracking::CODE.'-'.$token, $payload['idempotencyKey']);
                self::assertStringContainsString("/e/ny/open/$token.gif", $letter['html']);
                foreach (['html', 'text'] as $format) {
                    foreach (['gift', 'instagram', 'telegram'] as $target) {
                        self::assertStringContainsString("/e/ny/c/$token/$target", $letter[$format]);
                    }
                }
                $unsubscribe = trim($letter['headers']['List-Unsubscribe'], '<>');
                self::assertStringContainsString($unsubscribe, $letter['html']);
                $path = parse_url($unsubscribe, PHP_URL_PATH);
                $browser->request('GET', $path);
                self::assertResponseIsSuccessful();
                $count = fn () => (int) $db->fetchOne("SELECT COUNT(*) FROM campaign_event e JOIN campaign_recipient r ON r.id = e.recipient_id WHERE r.token = ? AND e.kind = 'unsubscribe'", [$token]);
                self::assertSame(0, $count());
                foreach ([1, 2] as $attempt) {
                    $browser->request('POST', $path, ['List-Unsubscribe' => 'One-Click']);
                    self::assertResponseIsSuccessful();
                    self::assertSame(1, $count());
                }
            }
            self::assertNotNull($db->fetchOne('SELECT unsubscribed_at FROM brand_marketing_consent WHERE email = ?', [$owner->getEmail()]));
            self::assertNotNull($db->fetchOne("SELECT unsubscribed_at FROM newsletter_subscriber WHERE email = 'ny27-ok@example.org'"));

            // An accepted response without a task UUID is ambiguous. Never send again automatically.
            $pending = UserFactory::withEmail($container, 'ny27-ambiguous@example.org');
            $pending->setEmailVerifiedAt(new \DateTimeImmutable());
            $em->persist((new NewsletterSubscriber())->setEmail($pending->getEmail())->confirm());
            $em->flush();
            self::assertSame(1, $command->execute($send));
            self::assertSame(0, $command->execute($send));
            self::assertCount(3, $requests);
            self::assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM campaign_event e JOIN campaign_recipient r ON r.id = e.recipient_id WHERE r.user_id = ? AND r.sent_at IS NULL AND e.kind = 'failed'", [$pending->getId()]));
        } finally {
            $db->rollBack();
        }
    }
}
