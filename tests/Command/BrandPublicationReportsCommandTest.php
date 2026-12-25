<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BrandPublicationReportsCommand;
use App\Entity\BrandUser;
use App\Repository\BrandRepository;
use App\Repository\BrandTrafficRepository;
use App\Service\BrandReportInbox;
use App\Tests\Controller\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Twig\Environment;

final class BrandPublicationReportsCommandTest extends WebTestCase
{
    public function testFirstRunAfterBothDeadlinesSendsOneReportPerRecipient(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $inbox = $c->get(BrandReportInbox::class);
        $clock = new MockClock(new \DateTimeImmutable());
        $db->beginTransaction();
        try {
            foreach (['one' => false, 'both' => true] as $scope => $followup) {
                [$user, $brand] = UserFactory::brandOwnerWithBrand($c, 'late-report-'.$scope);
                $user->setEmailVerifiedAt($clock->now());
                $brand->setPublishedAt(\DateTime::createFromImmutable($clock->now()->modify('-'.$inbox->followupDay.' days')));
                $em->flush();
                $member = $em->getRepository(BrandUser::class)->findOneBy(['user' => $user]);
                $inbox->configurePublication($member, true, $followup);
                $db->insert('brand_event_daily', ['brand_id' => $brand->getId(), 'event_type' => 'page_view',
                    'cnt' => 1, 'day' => $clock->now()->modify('-1 day')->format('Y-m-d')]);
                $members[$scope] = $member;
            }
            $tester = new CommandTester(new BrandPublicationReportsCommand($inbox,
                $c->get(BrandRepository::class), new BrandTrafficRepository($db, $clock), $clock, $c->get(Environment::class)));
            self::assertSame(0, $tester->execute([]));
            self::assertEmailCount(2);
            self::assertSame(0, $tester->execute([]));
            self::assertEmailCount(2);
            foreach ($members as $scope => $member) {
                $prefs = $inbox->publicationPreferences($member);
                self::assertNotNull($prefs['publication_sent_at']);
                self::assertSame($scope === 'both', $prefs['recurring_sent_at'] !== null);
            }
        } finally {
            $db->rollBack();
        }
    }

    public function testPublicationCalendarAndAccessAtDelivery(): void
    {
        $client = self::createClient();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $clock = new MockClock(new \DateTimeImmutable('-31 days'));
        foreach (['active', 'cancelled', 'former', 'single'] as $scope) {
            [$user, $brand] = UserFactory::brandOwnerWithBrand($c, 'report-'.$scope);
            $user->setEmailVerifiedAt($clock->now());
            $brand->setPublishedAt(\DateTime::createFromImmutable($clock->now()));
            $member = $em->getRepository(BrandUser::class)->findOneBy(['user' => $user]);
            $em->flush();
            if ($scope === 'active') {
                $owner = $user;
                continue;
            }
            $inbox = $c->get(BrandReportInbox::class);
            $inbox->configurePublication($member, true, $scope !== 'single');
            if ($scope === 'former') {
                $member->setAcceptedAt(null);
                $em->flush();
            }
            if ($scope === 'cancelled') {
                $inbox->configurePublication($member, false, false);
            }
        }
        $client->loginUser($owner);
        $page = $client->request('GET', '/brand/notifications');
        self::assertResponseIsSuccessful();
        $client->submit($page->filter('#publication-reports')->form(), ['first' => true, 'followup' => true]);
        self::assertResponseRedirects('/brand/notifications');
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $tester = new CommandTester(new BrandPublicationReportsCommand($c->get(BrandReportInbox::class),
            $c->get(BrandRepository::class), new BrandTrafficRepository($db, $clock), $clock, $c->get(Environment::class)));
        $clock->sleep(7 * 86400 - 1);
        $tester->execute([]);
        self::assertEmailCount(0);
        $clock->sleep(1);
        $db->beginTransaction();
        $db->executeStatement('ALTER TABLE brand_event_daily RENAME TO unavailable_daily');
        self::assertSame(1, $tester->execute([]));
        self::assertEmailCount(0);
        $db->rollBack();
        $db->insert('brand_event_daily', ['brand_id' => $brand->getId(), 'event_type' => 'page_view',
            'cnt' => 11, 'day' => $clock->now()->modify('-1 day')->format('Y-m-d')]);
        $tester->execute(['--dry-run' => true]);
        self::assertEmailCount(0);
        $tester->execute([]);
        $tester->execute([]);
        self::assertEmailCount(2);
        $clock->sleep(23 * 86400);
        $tester->execute([]);
        $tester->execute([]);
        self::assertEmailCount(3);
        // Messenger records both queueing and transport delivery for the same email.
        $delivered = array_values(array_filter(self::getMailerEvents(), static fn ($event) => !$event->isQueued()));
        self::assertCount(3, $delivered);
        $followup = $delivered[2]->getMessage();
        self::assertEmailAddressContains($followup, 'To', $owner->getEmail());
        self::assertEmailHtmlBodyContains($followup, 'Отключить регулярные отчёты');
        self::assertEmailHtmlBodyNotContains($followup, 'платного размещения');
        $db->delete('brand_event_daily', ['brand_id' => $brand->getId()]);
        $db->executeStatement("DELETE FROM brand_report_request WHERE email LIKE 'harness-report-%@test.local'");
    }
}
