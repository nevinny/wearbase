<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Service\Agent\BrandIngestService;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;

final class BrandOwnerIngestTest extends AuthenticatedWebTestCase
{
    public function testRegistrationLogoImportRequiresMatchingRasterBytes(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $brand = (new Brand())->setSlug(uniqid('raster-'))->setTitle('Atelier');
        $em->persist($brand);
        $em->persist((new BrandModeration())->setBrand($brand));
        $em->flush();
        $import = $c->get(BrandIngestService::class);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"/>';
        ob_start();
        imagepng(imagecreatetruecolor(32, 32));
        $png = ob_get_clean();
        $dir = $c->getParameter('kernel.project_dir').'/public_html/images/logos/';
        try {
            foreach ([['svg', $svg], ['png', $svg], ['svg', $png], ['png', $png]] as $i => [$ext, $bytes]) {
                $import->upsert(['slug' => $brand->getSlug(), 'title' => $brand->getTitle(), 'agent_sync_version' => $i + 1,
                    'logo' => ['filename' => 'logo.'.$ext, 'content_base64' => base64_encode($bytes)]]);
                if ($bytes === $png && $ext === 'png') {
                    self::assertNotNull($brand->getLogo());
                    self::assertSame($png, file_get_contents($dir.$brand->getLogo()));
                } else {
                    self::assertNull($brand->getLogo());
                    self::assertSame([], glob($dir.$brand->getSlug().'-*'));
                }
            }
        } finally {
            foreach (glob($dir.$brand->getSlug().'-*') as $file) {
                unlink($file);
            }
        }
    }

    public function testStaleImportRespectsOwnerEditsAndDeletedLink(): void
    {
        $client = self::createClient();
        [$user, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'owner-ingest');
        $client->loginUser($user);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand->setLogoLocked(true);
        $em->flush();
        $payload = ['slug' => $brand->getSlug(), 'title' => 'Shop', 'city' => 'Москва',
            'description' => 'Прежнее описание', 'links' => [['type' => 'website', 'url' => 'https://shop.example']]];
        $service = self::getContainer()->get(BrandIngestService::class);
        $service->upsert($payload);
        $em->clear();
        $page = $client->request('GET', '/brand/profile');
        $form = $page->filterXPath('//form[.//textarea]')->form();
        $form['brand_profile_form[description]'] = '';
        $form['brand_profile_form[city]'] = 'Казань';
        $client->submit($form);
        self::assertResponseRedirects('/brand/profile');
        $page = $client->request('GET', '/brand/links');
        $client->submit($page->filter('form[action$="/delete"]')->form());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $brand = $em->find(Brand::class, $brand->getId());
        $service = self::getContainer()->get(BrandIngestService::class);
        $payload['logo'] = ['filename' => 'test.png', 'content_base64' => 'bad'];
        $payload['agent_sync_version'] = $brand->getAgentSyncVersion() + 1;
        $service->upsert($payload);
        $em->clear();
        $brand = $em->find(Brand::class, $brand->getId());
        self::assertSame('Казань', $brand->getCity());
        self::assertEmpty($brand->getDescription());
        self::assertNull($brand->getLogo());
        self::assertSame(0, $em->getRepository(BrandLink::class)->count(['brand' => $brand, 'status' => Statuses::Active]));
        // Другая транзакция завершила запись после чтения в identity map агента.
        $em->getConnection()->update('brand', ['agent_sync_version' => ++$payload['agent_sync_version'], 'city' => 'Пермь'], ['id' => $brand->getId()]);
        self::assertSame('skipped', $service->upsert($payload)['status']);
        self::assertSame('Пермь', $brand->getCity());
    }
}
