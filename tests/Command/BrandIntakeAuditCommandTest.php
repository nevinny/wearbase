<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Brand;
use App\Entity\BrandClaim;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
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
                        $brand->setMergedInto($target);
                    } else {
                        $mod->setAdminNote('Перенос по claim ' . $claim->getId());
                    }
                }
                if ($live) {
                    $target->setPublishedAt(new \DateTime());
                }
                $em->persist((new BrandUser())->setBrand($target)->setUser($owner)->setRole('owner')->setAcceptedAt(new \DateTimeImmutable()));
                $em->flush();
                $ids[$mod->getId()] = $target->getId();
            }
            $tester = new CommandTester((new Application(self::$kernel))->find('app:brand:intake-audit'));
            $tester->execute([]);
            $tester->assertCommandIsSuccessful();
            $rows = array_map(fn ($s) => json_decode($s, true, 512, JSON_THROW_ON_ERROR), explode("\n", trim($tester->getDisplay())));
            self::assertSame($ids, array_column($rows, 'target_id', 'id'));
            self::assertEquals(['published'=>7, 'transferred'=>2, 'archived'=>2, 'queued'=>1], array_count_values(array_column($rows, 'outcome')));
            self::assertCount(3, array_filter(array_column($rows, 'email_verified_at')));
            self::assertStringNotContainsString('@example.org', $tester->getDisplay());
        } finally {
            $em->rollback();
        }
    }
}
