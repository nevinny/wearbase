<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BrandIntakeAuditCommand;
use App\Entity\Brand;
use App\Entity\BrandClaim;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

final class BrandIntakeAuditCommandTest extends KernelTestCase
{
    public function testOnlyFullyObservedRegistrationsAndFirstEventsCount(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            $anchor = new \DateTimeImmutable('2002-03-04 12:00:00');
            $end = $anchor->modify('+7 days');
            $reviews = [];
            foreach (['exact', 'late', 'pending', 'test', 'legacy', 'duplicate'] as $kind) {
                $brand = (new Brand())->setTitle($kind)->setSlug('weekly-'.$kind);
                if ($kind === 'duplicate') {
                    $brand->setMergedInto($reviews['exact']->getBrand());
                }
                $em->persist($brand);
                $review = (new BrandModeration())->setBrand($brand);
                if ($kind !== 'legacy') {
                    $review->startObservation($kind === 'test');
                }
                $em->persist($review);
                $reviews[$kind] = $review;
            }
            $em->flush();
            $brand = $reviews['exact']->getBrand();
            $owner = (new User())->setEmail('week@example.org')->setPassword('unused');
            $em->persist($owner);
            $em->persist((new BrandUser())->setBrand($brand)->setUser($owner)->setRole('owner')->setAcceptedAt($anchor));
            $em->persist((new BrandClaim())->setBrand($brand)->setUser($owner));
            $em->flush();
            $owner->setEmailVerifiedAt($end);
            $brand->markNiche('in', null, $anchor)->markOrigin('ru', null, $anchor)->setLogo('logo.png')->setDescription('Demo');
            $reviews['exact']->setIdentityMatch('confirmed');
            $brand->addLink($link = (new BrandLink())->setSlug('official-week')->setLinkType('website')->setLinkUrl('https://brand.example'));
            $em->persist($link);
            $em->persist((new Product())->setBrand($brand)->setTitle('Product'));
            $em->flush();
            $mods = $em->getRepository(BrandModeration::class);
            $mods->recordOwnerVisit($brand, $anchor);
            $mods->recordOwnerVisit($brand, $end);
            $mods->recordOwnerVisit($brand, $end->modify('+1 day'));
            $row = $db->fetchAssociative('SELECT * FROM brand_moderation WHERE brand_id=?', [$brand->getId()]);
            self::assertSame($end->format('Y-m-d H:i:s'), $row['owner_returned_at']);
            self::assertSame($row['owner_returned_at'], $row['first_verified_at']);
            self::assertNotNull($row['first_product_at']);
            self::assertNotNull($row['first_ready_at']);
            foreach ($reviews as $kind => $review) {
                $db->update('brand_moderation', [
                    'created_at' => ($kind === 'pending' ? $anchor->modify('+1 second') : $anchor)->format('Y-m-d H:i:s'),
                    'first_verified_at' => $end->format('Y-m-d H:i:s'),
                    'first_ready_at' => ($kind === 'late' ? $end->modify('+1 second') : $end)->format('Y-m-d H:i:s'),
                ], ['id' => $review->getId()]);
            }
            $repo = self::getContainer()->get(\App\Repository\BrandIntakeRepository::class);
            $week = $anchor->format('Y-m-d');
            $first = static function (\DateTimeImmutable $at) use ($repo): array {
                $audit = new CommandTester(new BrandIntakeAuditCommand($repo, new MockClock($at)));
                $audit->execute(['--first-complete' => true]);
                $audit->assertCommandIsSuccessful();

                return json_decode($audit->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            };
            $waiting = $first($end);
            self::assertSame('pending', $waiting['state']);
            self::assertSame(1, $waiting['pending']);
            self::assertNull($waiting['rate']);
            $complete = $first($end->modify('+1 second'));
            self::assertSame('ready', $complete['state']);
            self::assertSame($week, $complete['week']);
            self::assertSame(3, $complete['eligible']);
            self::assertSame(2, $complete['activated']);
            self::assertSame(2 / 3, $complete['rate']);
            self::assertSame(1, $complete['verified_only']);
            self::assertSame(0, $complete['ready_only'] + $complete['neither']);
            self::assertSame($complete, $first($end->modify('+1 week')));
            $sample = $repo->weekly($end)[$week];
            foreach (['eligible'=>2, 'activated'=>1, 'pending'=>1, 'tests'=>1, 'duplicates'=>1, 'unknown'=>1, 'rate'=>0.5] as $key=>$value) {
                self::assertSame($value, $sample[$key], $key);
            }
            self::assertSame(0, $repo->weekly($end->modify('-1 second'))[$week]['eligible']);
            self::assertSame(2, $repo->weekly($end->modify('+1 day'))[$week]['activated']);
            $tester = new CommandTester((new Application(self::$kernel))->find('app:brand:intake-audit'));
            $tester->execute(['--weekly' => true]);
            $tester->assertCommandIsSuccessful();
            self::assertStringContainsString('"claims":1', $tester->getDisplay());
            foreach ($reviews as $review) {
                $db->update('brand_moderation', ['observed' => 0], ['id' => $review->getId()]);
            }
            self::assertSame(['rate' => null, 'state' => 'no_observations', 'week' => null], $first($end));
        } finally {
            $db->rollBack();
        }
    }

    public function testWeeklyGroupsDoNotOverlap(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            $start = new \DateTimeImmutable('2003-03-03 10:00:00');
            $end = $start->modify('+7 days');
            $at = $end->format('Y-m-d H:i:s');
            $late = $end->modify('+1 second')->format('Y-m-d H:i:s');
            foreach ([[$at, $at], [$at, $late], [null, $at], [$late, null], [null, null]] as $i => [$verified, $ready]) {
                $brand = (new Brand())->setTitle("Funnel $i")->setSlug("funnel-$i");
                $review = (new BrandModeration())->setBrand($brand);
                $review->startObservation(false);
                $em->persist($brand);
                $em->persist($review);
                $em->flush();
                $db->update('brand_moderation', [
                    'created_at' => $start->format('Y-m-d H:i:s'),
                    'first_verified_at' => $verified, 'first_ready_at' => $ready,
                ], ['id' => $review->getId()]);
            }
            $repo = self::getContainer()->get(\App\Repository\BrandIntakeRepository::class);
            $keys = ['activated', 'verified_only', 'ready_only', 'neither'];
            foreach ([-1 => [0, 0, 0, 0], 0 => [1, 1, 1, 2], 1 => [1, 1, 1, 2]] as $offset => $expected) {
                $week = $repo->weekly($end->modify("$offset seconds"))[$start->format('Y-m-d')];
                self::assertSame($expected, array_map(static fn ($key) => $week[$key], $keys));
                self::assertSame($week['eligible'], array_sum($expected));
                self::assertSame($offset < 0 ? null : 0.2, $week['rate']);
            }
        } finally {
            $db->rollBack();
        }
    }

    public function testAnonymizedRegistrationSnapshot(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->beginTransaction();
        try {
            $demo = (new Brand())->setTitle('Demo')->setSlug('demo-check');
            $em->persist($demo);
            $em->persist((new BrandModeration())->setBrand($demo)->setSource('claim'));

            // Срез 24.12.2026 без имён, адресов, исходных ID и текстов модератора.
            $snapshot = [
                ['new', 'archived', true, null, false],
                ['active', 'approved', true, null, true],
                ['new', 'archived', false, null, false],
                ['deleted', 'rejected', false, 'claim', true],
                ['active', 'approved', false, null, true],
                ['active', 'approved', true, null, true],
                ['deleted', 'approved', false, 'merge', true],
                ['active', 'approved', false, null, true],
                ['active', 'approved', false, null, true],
                ['active', 'approved', false, null, true],
                ['active', 'approved', false, null, true],
                ['new', 'queued', false, null, false],
            ];
            $ids = [];
            foreach ($snapshot as $i => [$state, $decision, $verified, $transfer, $live]) {
                $brand = (new Brand())->setTitle("Test $i")->setSlug("test-self-$i")->setStatus(Statuses::from($state));
                $em->persist($brand);
                $mod = (new BrandModeration())->setBrand($brand)->setStatus($decision);
                $em->persist($mod);
                $owner = (new User())->setEmail("test-$i@example.org")->setPassword('unused');
                if ($verified) {
                    $owner->setEmailVerifiedAt(new \DateTimeImmutable());
                }
                $em->persist($owner);
                $target = $brand;
                if ($transfer) {
                    $target = (new Brand())->setTitle($brand->getTitle())->setSlug("existing-$i")->setStatus(Statuses::Active);
                    $em->persist($target);
                    $claim = (new BrandClaim())->setBrand($target)->setUser($owner)->setStatus('approved');
                    $em->persist($claim);
                    $em->flush();
                    if ($transfer === 'merge') {
                        $brand->setMergedInto($target)->setPublishPending(true);
                        $claim->setVerifiedVia('admin')->setReviewedAt(new \DateTimeImmutable());
                    } else {
                        $mod->setAdminNote('Перенос по claim ' . $claim->getId());
                    }
                }
                if ($live) {
                    $target->setPublishedAt(new \DateTime());
                    $target->setLogo('test.png')->setDescription('Шьём куртки');
                    $link = (new BrandLink())->setLinkType('website')->setLinkUrl('https://brand.example')
                        ->setSlug("website-$i")->setTitle('Сайт');
                    $target->addLink($link);
                    $em->persist($link);
                    $product = (new Product())->setBrand($target)->setTitle("Product $i")->setPrice(100.0);
                    $em->persist($product);
                    $em->persist((new ProductImage())->setProduct($product)->setPreview('test.jpg')
                        ->setTitle('Test')->setSlug("photo-$i"));
                }
                $em->persist((new BrandUser())->setBrand($target)->setUser($owner)->setRole('owner')->setAcceptedAt(new \DateTimeImmutable()));
                $em->flush();
                $ids[$mod->getId()] = $target->getId();
            }
            $tester = new CommandTester((new Application(self::$kernel))->find('app:brand:intake-audit'));
            $changes = $em->getConnection()->fetchOne('SELECT total_changes()');
            $tester->execute([]);
            $tester->assertCommandIsSuccessful();
            $first = $tester->getDisplay();
            $tester->execute([]);
            self::assertSame($first, $tester->getDisplay());
            self::assertSame($changes, $em->getConnection()->fetchOne('SELECT total_changes()'));
            $rows = array_map(fn ($s) => json_decode($s, true, 512, JSON_THROW_ON_ERROR), explode("\n", trim($tester->getDisplay())));
            self::assertSame($ids, array_column($rows, 'target_id', 'id'));
            self::assertEquals(['published'=>7, 'transferred'=>2, 'archived'=>2, 'queued'=>1], array_count_values(array_column($rows, 'outcome')));
            self::assertCount(3, array_filter(array_column($rows, 'email_verified_at')));
            self::assertContains('review_publication', $rows[1]['proposals']);
            self::assertSame(1, $rows[3]['product_photos']);
            self::assertStringContainsString('фотографии', $rows[3]['next']);
            self::assertStringContainsString('архиве', $rows[0]['next']);
            self::assertStringContainsString('официальный источник', $rows[11]['next']);
            self::assertSame(['publication', 'photos', 'permission'], $rows[11]['promotion_blockers']);
            self::assertSame(['authority', 'price', 'seller'], $rows[11]['sales_blockers']);
            self::assertContains('links', $rows[11]['catalog_blockers']);
            self::assertStringNotContainsString('@example.org', $tester->getDisplay());
            self::assertSame(1, $tester->execute(['--quality' => true]));
            $quality = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(count($rows), $quality['checked']);
            self::assertSame(['unsafe_pending' => 1], $quality['errors']);
            self::assertGreaterThan(0, $quality['warnings']['review_publication']);
            self::assertSame(['checked', 'errors', 'warnings'], array_keys($quality));
            self::assertStringNotContainsString('@', $tester->getDisplay());
            self::assertSame(2, $tester->execute(['--quality' => true, '--weekly' => true]));
            $repair = new CommandTester((new Application(self::$kernel))->find('app:brand:intake-repair'));
            $repair->execute([]);
            $preview = $repair->getDisplay();
            self::assertSame($changes, $em->getConnection()->fetchOne('SELECT total_changes()'));
            $old = json_decode($preview, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($rows[6]['original_id'], $old['original_id']);
            $file = tempnam(sys_get_temp_dir(), 'intake');
            try {
                $db = $em->getConnection();
                $apply = ['--apply-from' => $file];
                file_put_contents($file, $preview);
                $db->update('brand', ['title' => 'Owner edit'], ['id' => $old['original_id']]);
                $repair->execute($apply);
                self::assertSame('{"changed":[]}', trim($repair->getDisplay()));
                self::assertSame('Owner edit', $db->fetchOne('SELECT title FROM brand WHERE id=?', [$old['original_id']]));
                $repair->execute([]);
                file_put_contents($file, $repair->getDisplay());
                $repair->execute($apply);
                self::assertSame([$old['original_id']], json_decode($repair->getDisplay(), true)['changed']);
                $repair->execute($apply);
                self::assertSame('{"changed":[]}', trim($repair->getDisplay()));
                self::assertSame(0, $db->fetchOne('SELECT publish_pending FROM brand WHERE id=?', [$old['original_id']]));
                $changes = $db->fetchOne('SELECT total_changes()');
                self::assertSame(0, $tester->execute(['--quality' => true]));
                self::assertSame($changes, $db->fetchOne('SELECT total_changes()'));
                $db->update('brand', ['publish_pending' => 1], ['id' => $rows[0]['original_id']]);
                self::assertSame(1, $tester->execute(['--quality' => true]));
                $db->update('brand_moderation', ['is_test' => 1], ['id' => $rows[0]['id']]);
                self::assertSame(0, $tester->execute(['--quality' => true]));
                $db->delete('brand_user', ['brand_id' => $rows[1]['target_id']]);
                self::assertSame(1, $tester->execute(['--quality' => true]));
                self::assertStringContainsString('"check_owners":1', $tester->getDisplay());
            } finally {
                unlink($file);
            }
        } finally {
            $em->rollback();
        }
    }
}
