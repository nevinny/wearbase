<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BrandModeration;
use Doctrine\ORM\EntityManagerInterface;

final class BrandTrafficDashboardTest extends AuthenticatedWebTestCase
{
    public function testHistoryIsScopedToCurrentAuthorizedBrand(): void
    {
        $client = self::createClient();
        [$owner, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'stats-owner');
        [$other, $foreign] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'stats-other');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $em->persist((new BrandModeration())->setBrand($foreign));
        $em->flush();
        $day = static fn (int $days) => (new \DateTimeImmutable("-$days days"))->format('Y-m-d');
        foreach ([[$foreign, 35, 3000], [$foreign, 1, 9000], [$brand, 29, 500], [$brand, 28, 10], [$brand, 1, 11], [$brand, 0, 100]] as [$item, $ago, $value]) {
            $db->insert('brand_event_daily', ['brand_id' => $item->getId(), 'event_type' => 'page_view', 'day' => $day($ago), 'cnt' => $value]);
        }
        $db->insert('brand_event_daily', ['brand_id' => $foreign->getId(), 'event_type' => 'catalog_impression', 'day' => $day(3), 'cnt' => 4]);
        $total = $db->fetchOne("SELECT SUM(cnt) FROM brand_event_daily WHERE brand_id=? AND event_type='page_view' AND day BETWEEN ? AND ?", [$brand->getId(), $day(28), $day(1)]);
        self::assertSame(21, (int) $total);
        $client->loginUser($owner);
        $client->request('GET', '/brand/dashboard?brand_id='.$foreign->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-metric="page_view"]', (string) $total);
        self::assertSelectorTextSame('[data-metric="catalog_impression"]', '0');
        self::assertSelectorTextContains('#brand-traffic', 'Неполный период');
        self::assertSelectorCount(28, '#brand-traffic tbody tr');
        $client->loginUser($other);
        $client->request('GET', '/brand/dashboard?brand_id='.$brand->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#brand-traffic');
    }
}
