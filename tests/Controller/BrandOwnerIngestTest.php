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

    public function testOptionalFoundingYearDoesNotBlockReviewedProfile(): void
    {
        $client = self::createClient();
        [$user, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'year-review');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand->setStatus(Statuses::New);
        $review = (new BrandModeration())->setBrand($brand)->setStatus(BrandModeration::STATUS_REVIEWED)
            ->setMissing(['founding_year']);
        $em->persist($review);
        $em->flush();
        $client->loginUser($user);

        foreach (['/brand/products', '/brand/profile'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextNotContains('body', 'Карточка пока не опубликована — не хватает данных');
        }
        self::assertSelectorExists('label[for="brand_profile_form_foundingYear"]');
        self::assertSelectorExists('input#brand_profile_form_foundingYear:not([required])');
        $field = 'brand_profile_form[foundingYear]';
        foreach (['0999', '20ab', '20000', (string) ((int) date('Y') + 1)] as $invalid) {
            $client->submitForm('Сохранить', [$field => $invalid]);
            self::assertSelectorTextContains('body', 'Укажите год основания');
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $em->clear();
            self::assertNull($em->find(Brand::class, $brand->getId())->getFoundingYear());
        }
        foreach ([date('Y'), ''] as $year) {
            $client->submitForm('Сохранить', [$field => $year]);
            self::assertResponseRedirects('/brand/profile');
            $client->followRedirect();
            self::assertInputValueSame($field, $year);
            $saved = self::getContainer()->get(EntityManagerInterface::class)->find(Brand::class, $brand->getId());
            self::assertSame($year ?: null, $saved->getFoundingYear());
        }
    }

    public function testModerationEmailKeepsRequiredCorrectionsOnly(): void
    {
        self::bootKernel();
        $review = (new BrandModeration())->setStatus(BrandModeration::STATUS_CHANGES_REQUESTED)
            ->setMissing(['founding_year', 'price', 'logo'])->setRedFlags(['product_without_price']);
        $twig = self::getContainer()->get('twig');
        $context = ['moderation' => $review, 'brand' => (new Brand())->setTitle('Atelier')];
        $html = $twig->render('emails/brand_moderation_result.html.twig', $context);
        self::assertStringContainsString('логотип бренда', $html);
        self::assertStringNotContainsString('год основания', $html);
        self::assertStringNotContainsString('цена', $html);
        self::assertSame(['founding_year', 'price', 'logo'], $review->getMissing());
        $review->setMissing(['founding_year']);
        $html = $twig->render('emails/brand_moderation_result.html.twig', $context);
        self::assertStringContainsString('Проверьте статус карточки', $html);
    }

    public function testStaleImportRespectsOwnerEditsAndDeletedLink(): void
    {
        $client = self::createClient();
        [$user, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'owner-ingest');
        $client->loginUser($user);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand->setLogoLocked(true);
        $em->flush();
        $payload = ['slug' => $brand->getSlug(), 'title' => 'Shop', 'city' => 'Москва', 'foundingYear' => '1999',
            'description' => 'Прежнее описание', 'links' => [['type' => 'website', 'url' => 'https://shop.example']]];
        $service = self::getContainer()->get(BrandIngestService::class);
        $service->upsert($payload);
        $em->clear();
        $page = $client->request('GET', '/brand/profile');
        $form = $page->filterXPath('//form[.//textarea]')->form();
        $form['brand_profile_form[description]'] = '';
        $form['brand_profile_form[city]'] = 'Казань';
        $form['brand_profile_form[foundingYear]'] = '2010';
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
        self::assertSame('2010', $brand->getFoundingYear());
        self::assertEmpty($brand->getDescription());
        self::assertNull($brand->getLogo());
        self::assertSame(0, $em->getRepository(BrandLink::class)->count(['brand' => $brand, 'status' => Statuses::Active]));
        // Другая транзакция завершила запись после чтения в identity map агента.
        $em->getConnection()->update('brand', ['agent_sync_version' => ++$payload['agent_sync_version'], 'city' => 'Пермь'], ['id' => $brand->getId()]);
        self::assertSame('skipped', $service->upsert($payload)['status']);
        self::assertSame('Пермь', $brand->getCity());
    }
}
