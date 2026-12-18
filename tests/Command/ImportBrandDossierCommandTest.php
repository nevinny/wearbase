<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Brand;
use App\Entity\BrandImage;
use App\Entity\BrandRagPipeline;
use App\Entity\BrandSourceDocument;
use App\Entity\BrandSourceUrl;
use App\Service\Agent\BrandIngestService;
use App\Service\Agent\BrandPayloadAssembler;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Досье → бренд на Mac → посылка → приём на проде: фото доезжают, повтор ничего не дублирует. */
final class ImportBrandDossierCommandTest extends KernelTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->dir = sys_get_temp_dir() . '/dossier-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/images', 0775, true);
        foreach (['01.jpg' => 10, '02.jpg' => 200] as $name => $red) {
            $im = imagecreatetruecolor(20, 30);
            imagefill($im, 0, 0, (int) imagecolorallocate($im, $red, 0, 0));
            imagejpeg($im, $this->dir . '/images/' . $name);
        }
        file_put_contents($this->dir . '/images/evil.jpg', '<?php echo 1;');
        file_put_contents($this->dir . '/facts.md', 'Бренд шьёт сноубордические костюмы на заказ в Междуреченске.');
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/images/*') ?: [], glob($this->dir . '/*.*') ?: []) as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/images');
        rmdir($this->dir);
        foreach (glob(self::getContainer()->getParameter('kernel.project_dir') . '/public_html/images/brands/dossier-test-*') ?: [] as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    public function testDossierReachesProductionWithoutDuplicates(): void
    {
        $brand = $this->brand('dossier-test-a');
        $this->dossier('dossier-test-a', true);

        $this->assertSame(0, $this->import());
        $this->assertSame(0, $this->import());

        $em = $this->em();
        $em->clear();
        $brand = $em->find(Brand::class, $brand->getId());
        $this->assertCount(2, $brand->getImages(), 'файл с PHP внутри — не картинка, повторный импорт не дублирует');
        $this->assertCount(1, $brand->getLinks());
        $this->assertSame('Междуреченск', $brand->getCity());
        $sources = $em->getRepository(BrandSourceUrl::class)->findBy(['brand' => $brand]);
        $this->assertSame(['https://dossier-test.example/'], array_map(static fn (BrandSourceUrl $u): string => $u->getUrl(), $sources), 'Instagram в очередь скачивания не идёт');
        $this->assertCount(1, $em->getRepository(BrandSourceDocument::class)->findBy(['brand' => $brand]));
        $this->assertSame(BrandRagPipeline::STATUS_SCRAPED, $em->getRepository(BrandRagPipeline::class)->findOneBy(['brand' => $brand])->getStatus());

        $images = self::getContainer()->get(BrandPayloadAssembler::class)->assemble($brand)['images'];
        $this->assertCount(2, $images);

        $ingest = self::getContainer()->get(BrandIngestService::class);
        $payload = ['slug' => 'dossier-test-prod', 'title' => 'Прод', 'images' => $images];
        $ingest->upsert($payload + ['agent_sync_version' => 1]);
        $ingest->upsert($payload + ['agent_sync_version' => 2]);

        $rows = $this->images('dossier-test-prod');
        $this->assertCount(2, $rows);
        $this->assertSame(BrandImage::FRAME_PRODUCT_PERSON, $rows[0]->getFrameKind());
        $this->assertFileExists(self::getContainer()->getParameter('kernel.project_dir') . '/public_html/images/brands/' . $rows[0]->getPreview());
    }

    public function testOwnerGalleryIsNotTouched(): void
    {
        $brand = $this->brand('dossier-test-owner');
        $own = (new BrandImage())->setBrand($brand)->setPreview('own.jpg');
        $own->setSlug('moe-foto');
        $this->em()->persist($own);
        $this->em()->flush();

        self::getContainer()->get(BrandIngestService::class)->upsert([
            'slug' => 'dossier-test-owner', 'title' => 'Владелец', 'agent_sync_version' => 5,
            'images' => [['content_base64' => base64_encode((string) file_get_contents($this->dir . '/images/01.jpg'))]],
        ]);

        $this->assertCount(1, $this->images('dossier-test-owner'));
    }

    public function testNotABrandIsRejected(): void
    {
        $this->brand('dossier-test-b');
        $this->dossier('dossier-test-b', false);

        $this->assertSame(1, $this->import());
        $this->assertSame([], $this->images('dossier-test-b'));
    }

    private function dossier(string $slug, bool $isBrand): void
    {
        file_put_contents($this->dir . '/dossier.json', json_encode([
            'slug' => $slug, 'is_brand' => $isBrand, 'city' => 'Междуреченск',
            'links' => [['title' => 'Сайт', 'url' => 'https://dossier-test.example/']],
            'sources' => [
                ['type' => 'own_site', 'url' => 'https://dossier-test.example/'],
                ['type' => 'social', 'url' => 'https://www.instagram.com/dossier/'],
            ],
            'images' => [
                ['file' => 'images/01.jpg', 'frame_kind' => 'product_person'],
                ['file' => 'images/02.jpg', 'frame_kind' => 'выдумка'],
                ['file' => 'images/evil.jpg'],
            ],
        ]));
    }

    private function import(): int
    {
        return (new CommandTester((new Application(self::$kernel))->find('app:brand:import-dossier')))->execute(['dir' => $this->dir]);
    }

    private function brand(string $slug): Brand
    {
        $brand = (new Brand())->setTitle($slug)->setSlug($slug)->setStatus(Statuses::New);
        $this->em()->persist($brand);
        $this->em()->flush();

        return $brand;
    }

    /** @return list<BrandImage> */
    private function images(string $slug): array
    {
        $this->em()->clear();
        $brand = $this->em()->getRepository(Brand::class)->findOneBy(['slug' => $slug]);

        return $this->em()->getRepository(BrandImage::class)->findBy(['brand' => $brand], ['sortOrder' => 'ASC']);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine.orm.entity_manager');
    }
}
