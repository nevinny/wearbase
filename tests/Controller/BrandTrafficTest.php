<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandLink;
use App\Repository\BrandTrafficRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BrandTrafficTest extends WebTestCase
{
    public function testVisibleCatalogAndPageEventsAreIndependentOfEntryAndOutboundClicks(): void
    {
        $client = self::createClient([], ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '192.0.2.33']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand = (new Brand())->setSlug('traffic-test')->setTitle('Traffic');
        $em->persist($brand);
        $links = [];
        foreach (['https://brand.example/shop', 'https://vk.com/shop'] as $i => $target) {
            $links[] = $link = (new BrandLink())->setBrand($brand)->setSlug('test-'.$i)->setLinkUrl($target);
            $em->persist($link);
        }
        $em->flush();
        $id = $brand->getId();
        $client->jsonRequest('POST', '/brand-data/traffic/catalog_impression', [$id, $id]);
        self::assertResponseStatusCodeSame(204);
        foreach (['https://wearbase.ru/ru/brands', 'https://search.example/'] as $ref) {
            $client->jsonRequest('POST', '/brand-data/traffic/page_view', [$id], ['HTTP_REFERER' => $ref]);
            self::assertResponseStatusCodeSame(204);
        }
        $client->jsonRequest('POST', '/brand-data/traffic/page_view', [$id], ['HTTP_USER_AGENT' => 'ExampleBot']);
        foreach ($links as $link) {
            $client->request('GET', '/go/'.$link->getId());
            self::assertResponseRedirects($link->getLinkUrl());
            $client->request('GET', '/go/'.$link->getId(), [], [], ['HTTP_USER_AGENT' => 'ExampleBot']);
        }
        $traffic = self::getContainer()->get(BrandTrafficRepository::class);
        $today = new \DateTimeImmutable('today');
        $metrics = $traffic->summary($id, $today->modify('-27 days'), $today)['metrics'];
        self::assertSame([1, 2, 1, 1], array_column($metrics, 'value'));
        self::assertFalse($metrics['page_view']['complete']);
        $first = new \DateTimeImmutable($metrics['page_view']['since']);
        self::assertNull($traffic->summary($id, $first->modify('-2 days'), $first->modify('-1 day'))['metrics']['page_view']['value']);
    }
}
