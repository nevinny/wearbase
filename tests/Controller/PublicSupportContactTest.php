<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class PublicSupportContactTest extends WebTestCase
{
    private const INBOX = 'hello@mail.wearbase.ru';

    public function testSupportLinksUseTheInboundMailbox(): void
    {
        $client = static::createClient();
        foreach (['terms', 'privacy', 'cookies', 'personal-data-consent', 'for-brands/placement/offer', 'returns', 'about'] as $page) {
            $this->supportLinks($client->request('GET', '/ru/'.$page));
        }
        $query = $this->supportLinks($client->request('GET', '/ru/for-brands'));
        self::assertSame('Отчёт WEARBASE', $query['subject']);
    }

    public function testBrandContactLinksKeepTheReportDetails(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $brand = (new Brand())->setSlug('support-test')->setTitle('Support Test')->setStatus(Statuses::Active);
        $em->persist($brand);
        $em->flush();

        try {
            $query = $this->supportLinks($client->request('GET', '/ru/for-brands/report/support-test'));
            self::assertSame('Отчёт WEARBASE / support-test', $query['subject']);
            self::assertSame('Прошу прислать отчёт по карточке https://wearbase.ru/ru/brands/support-test', $query['body']);

            $client->loginUser(UserFactory::customer(static::getContainer()));
            $this->supportLinks($client->request('GET', '/brand-claim/'.$brand->getId()));
        } finally {
            $em->getConnection()->delete('brand', ['id' => $brand->getId()]);
        }
    }

    private function supportLinks(Crawler $page): array
    {
        self::assertResponseIsSuccessful();
        $links = $page->filter('a[href^="mailto:"]');
        self::assertNotSame(0, $links->count(), $page->getUri());
        foreach ($links as $link) {
            self::assertSame(self::INBOX, trim($link->textContent));
            self::assertSame('mailto:'.self::INBOX, explode('?', $link->getAttribute('href'))[0]);
        }

        parse_str((string) parse_url($links->attr('href'), PHP_URL_QUERY), $query);

        return $query;
    }
}
