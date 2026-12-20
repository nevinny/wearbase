<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use Doctrine\DBAL\Connection;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BrandReportRequestControllerTest extends DatabaseDependentWebTestCase
{
    private KernelBrowser $client;
    private const PATH = '/ru/for-brands/report/';
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipIfNoDatabase();
        // Кэш лимитера переживает перезапуски PHPUnit. Тестируем реальный лимит с отдельного IP.
        $this->client = static::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2))]);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->ids) as $id) {
            $this->db()->delete('brand_report_request', ['brand_id' => $id]);
            $this->db()->delete('brand', ['id' => $id]);
        }
        parent::tearDown();
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }

    private function brand(string $slug): Brand
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $brand = (new Brand())->setSlug($slug)->setTitle($slug)->setStatus(Statuses::Active);
        $em->persist($brand);
        $em->flush();
        $this->ids[] = $brand->getId();

        return $brand;
    }

    private function form(string $slug): array
    {
        $page = $this->client->request('GET', self::PATH . $slug);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorNotExists('input[name="placement"][checked]');
        self::assertSelectorNotExists('input[name="consent"][checked]');
        self::assertStringNotContainsString('mc.yandex.ru', $this->client->getResponse()->getContent());

        return $page->selectButton('Запросить бесплатный отчёт')->form([
            'email' => 'Owner@Example.com', 'consent' => true,
        ])->getPhpValues();
    }

    public function testRequestIsPrivateAndDeduplicatedPerBrandWithoutLosingPlacementInterest(): void
    {
        $a = $this->brand('report-first')->getId();
        $this->brand('report-second');
        $path = self::PATH . 'report-first';
        $form = $this->form('report-first');
        $this->client->request('POST', $path, $form);
        self::assertResponseRedirects($path, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Запрос принят');
        self::assertStringNotContainsString('owner@example.com', strtolower($this->client->getResponse()->getContent()));
        $row = $this->db()->fetchAssociative('SELECT * FROM brand_report_request WHERE brand_id = ?', [$a]);
        self::assertSame('owner@example.com', $row['email']);
        self::assertSame(0, (int) $row['placement_requested']);
        self::assertSame(substr($row['created_at'], 0, 10), $row['request_day']);

        $form['email'] = ' owner@example.com ';
        foreach (['1', '0'] as $placement) {
            $this->client->request('POST', $path, ['placement' => $placement] + $form);
            self::assertResponseRedirects($path, 303);
        }
        self::assertSame([1], array_map('intval', $this->db()->fetchFirstColumn('SELECT placement_requested FROM brand_report_request WHERE brand_id = ?', [$a])));
        $second = $this->form('report-second');
        $this->client->request('POST', self::PATH . 'report-second', $form);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::PATH . 'report-second', $second);
        self::assertResponseRedirects(self::PATH . 'report-second', 303);
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT COUNT(*) FROM brand_report_request WHERE email = 'owner@example.com'"));
    }

    public function testInvalidDataHoneypotAndFloodNeverPersist(): void
    {
        $id = $this->brand('report-bad')->getId();
        $path = self::PATH . 'report-bad';
        $form = $this->form('report-bad');
        foreach ([['email' => 'broken'], ['email' => str_repeat('a', 255) . '@example.org'], ['consent' => '0'], ['consent' => 'yes']] as $bad) {
            $this->client->request('POST', $path, $bad + $form);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('[role="alert"]');
        }
        for ($i = 0; $i < 6; ++$i) {
            $this->client->request('POST', $path, ['company_site' => 'spam'] + $form);
            self::assertResponseRedirects($path, 303);
        }
        $this->client->request('POST', $path, $form);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM brand_report_request WHERE brand_id = ?', [$id]));
    }

    public function testUnavailableBrandsCannotBeRequested(): void
    {
        $this->brand('report-disabled')->setStatus(Statuses::Disabled);
        $this->brand('report-closed')->close();
        $this->brand('report-foreign')->markOrigin('foreign', null, null);
        $this->brand('report-unknown')->markOrigin('unknown', null, null);
        $this->brand('report-merged')->setMergedInto($this->brand('report-main'));
        static::getContainer()->get('doctrine.orm.entity_manager')->flush();
        foreach (['disabled', 'closed', 'foreign', 'unknown', 'merged', 'missing'] as $suffix) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, self::PATH . 'report-' . $suffix);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }
}
