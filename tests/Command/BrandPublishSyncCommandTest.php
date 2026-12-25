<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BrandPublishSyncCommand;
use App\Entity\Brand;
use App\Entity\BrandRagPipeline;
use App\Service\Moderation\SelfRegistrationMirror;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BrandPublishSyncCommandTest extends KernelTestCase
{
    public function testReviewedPairAndConflicts(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $mirror = new SelfRegistrationMirror($em);
        $brand = (new Brand())->setTitle('Atelier')->setSlug(uniqid('review'))->setDescription('Local');
        $em->persist($brand);
        $em->flush();
        $item = ['title' => 'ATELIER', 'slug' => $brand->getSlug(), 'prod_id' => 900003, 'status' => 'active', 'self_register' => true];
        $response = new MockResponse(json_encode(['items' => [$item]], JSON_THROW_ON_ERROR));
        $tester = new CommandTester(new BrandPublishSyncCommand(new MockHttpClient($response), $em, 'https://example.test', 'token', $mirror));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('адрес занят', $tester->getDisplay());
        self::assertNull($mirror->sync($item));
        self::assertNull($brand->getMirrorProdId());
        $brand->setMirrorProdId($item['prod_id']);
        $em->flush();
        self::assertSame($brand, $mirror->sync($item));
        self::assertSame($brand, $mirror->sync($item));
        self::assertSame('Atelier', $brand->getTitle());
        self::assertSame('Local', $brand->getDescription());
        self::assertSame(1, $em->getRepository(BrandRagPipeline::class)->count(['brand' => $brand]));
        self::assertNull($mirror->sync(['closed_at' => '2025-01-01'] + $item));
        $brand->close();
        self::assertNull($mirror->sync($item));
    }

    public function testMirrorIdentityAndOfflineRetry(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $mirror = new SelfRegistrationMirror($em);
        $item = ['title' => 'Atelier', 'slug' => uniqid('atelier'), 'prod_id' => 900001, 'status' => 'new', 'self_register' => true];
        self::assertNull($mirror->sync($item, true));
        $brand = $mirror->sync($item);
        self::assertNotSame($item['prod_id'], $brand->getId());
        self::assertFalse($brand->isPublishPending());
        self::assertFalse($brand->isPublished());
        self::assertSame($brand, $mirror->sync($item));
        self::assertSame(1, $em->getRepository(BrandRagPipeline::class)->count(['brand' => $brand]));
        self::assertNull($mirror->sync(['prod_id' => 900002] + $item));
        self::assertNull($mirror->sync(['merged_into_id' => 12] + $item));
        $item['slug'] .= '-new';
        self::assertSame($brand, $mirror->sync($item));
        self::assertSame($item['slug'], $brand->getSlug());
        $item['status'] = 'active';
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 503]),
            new MockResponse(json_encode(['items' => [$item]], JSON_THROW_ON_ERROR))]);
        $tester = new CommandTester(new BrandPublishSyncCommand($client, $em, 'https://example.test', 'token', $mirror));
        self::assertSame(1, $tester->execute([]));
        self::assertFalse($brand->isPublished());
        self::assertSame(0, $tester->execute([]));
        $em->clear();
        $copy = $em->getRepository(Brand::class)->findOneBy(['mirrorProdId' => $item['prod_id']]);
        self::assertTrue($copy->isPublished());
        self::assertFalse($copy->isPublishPending());
    }
}
