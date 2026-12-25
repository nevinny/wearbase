<?php

declare(strict_types=1);

namespace App\Tests\Command;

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
use Symfony\Component\Console\Tester\CommandTester;

final class BrandIntakeAuditCommandTest extends KernelTestCase
{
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
            } finally {
                unlink($file);
            }
        } finally {
            $em->rollback();
        }
    }
}
