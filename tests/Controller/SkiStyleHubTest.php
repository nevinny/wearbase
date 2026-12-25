<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandStyle;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;

/**
 * Сезонный хаб /ru/style/ski-snowboard: своя формулировка вместо «в стиле …», обычные стили
 * не задеты.
 */
final class SkiStyleHubTest extends DatabaseDependentWebTestCase
{
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipIfNoDatabase();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if ($entity !== null) {
                $em->remove($entity);
            }
        }
        $em->flush();
        $this->created = [];
        parent::tearDown();
    }

    public function testSkiHubUsesDemandWording(): void
    {
        $style = $this->makeStyle('ski-snowboard', 'Горные лыжи и сноуборд');
        foreach (['azimuth', 'nordski', 'coolzone'] as $slug) {
            $this->makeBrand($slug, $style);
        }

        $html = $this->get('/ru/style/ski-snowboard');

        $this->assertStringContainsString('Российские бренды горнолыжной и сноубордической одежды</h1>', $html);
        $this->assertStringContainsString('<title>Российские бренды горнолыжной и сноубордической одежды — 3 марок | WEARBASE</title>', $html);
        $this->assertStringNotContainsString('в стиле', $this->main($html));
        $this->assertStringNotContainsString('noindex', $html);
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);
        $names = [];
        foreach ($m[1] as $json) {
            $data = json_decode($json, true);
            $this->assertIsArray($data, 'Невалидный JSON-LD: ' . $json);
            $names[] = $data['@graph'][0]['name'] ?? null;
        }
        $this->assertContains('Российские бренды горнолыжной и сноубордической одежды | WEARBASE', $names);
    }

    public function testOrdinaryStyleWordingUnchanged(): void
    {
        $style = $this->makeStyle('ski-test-outdoor', 'Аутдор');
        $this->makeBrand('ski-test-outdoor-brand', $style);

        $html = $this->get('/ru/style/ski-test-outdoor');

        $this->assertStringContainsString('Бренды одежды в стиле Аутдор</h1>', $html);
        $this->assertStringContainsString('<title>Российские бренды одежды в стиле Аутдор — 1 марок | WEARBASE</title>', $html);
    }

    private function get(string $url): string
    {
        static::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    private function main(string $html): string
    {
        return substr($html, (int) strpos($html, '<h1'), (int) strpos($html, '← Все стили') - (int) strpos($html, '<h1'));
    }

    private function makeStyle(string $slug, string $title): BrandStyle
    {
        $style = (new BrandStyle())->setSlug($slug)->setTitle($title)->setStatus(Statuses::Active);
        $this->em()->persist($style);
        $this->em()->flush();
        $this->created[] = [BrandStyle::class, (int) $style->getId()];

        return $style;
    }

    private function makeBrand(string $slug, BrandStyle $style): Brand
    {
        $brand = (new Brand())->setTitle(ucfirst($slug))->setSlug($slug)->setStatus(Statuses::Active);
        $this->em()->persist($brand);
        $style->addBrand($brand);
        $this->em()->flush();
        $this->created[] = [Brand::class, (int) $brand->getId()];

        return $brand;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine.orm.entity_manager');
    }
}
