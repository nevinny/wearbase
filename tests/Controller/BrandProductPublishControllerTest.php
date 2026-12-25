<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;

/**
 * Тумблер публикации товара в ЛК бренда (/brand/products/{id}/publish).
 *
 * Регресс: `$product->getStatus() === 'active'` сравнивал enum со строкой (всегда false),
 * а `setStatus('active')` со строковым значением давал TypeError (500) при strict_types.
 */
final class BrandProductPublishControllerTest extends AuthenticatedWebTestCase
{
    private ?int $productId = null;
    private ?EntityManagerInterface $em = null;

    protected function tearDown(): void
    {
        if ($this->productId !== null && $this->em !== null && $this->em->isOpen()) {
            $product = $this->em->find(Product::class, $this->productId);
            if ($product !== null) {
                $this->em->remove($product);
                $this->em->flush();
            }
        }
        parent::tearDown();
    }

    public function testUnconfirmedOwnerCanSaveOnlyDraftAndCannotManagePaymentsOrTeam(): void
    {
        $client = self::createClient();
        $owner = UserFactory::withEmail(self::getContainer(), uniqid().'@example.org', ['ROLE_BRAND_OWNER', 'ROLE_BRAND_MANAGER']);
        $client->loginUser($owner);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand = (new Brand())->setSlug(uniqid('draft'))->setTitle('Draft')->setStatus(Statuses::New);
        $em->persist($brand);
        $em->persist((new BrandUser())->setUser($owner)->setBrand($brand)->setRole(BrandUser::ROLE_OWNER)->setAcceptedAt(new \DateTimeImmutable()));
        $em->persist((new BrandModeration())->setBrand($brand));
        $em->flush();
        $crawler = $client->request('GET', '/brand/products/new');
        $form = $crawler->selectButton('Создать товар')->form();
        $title = uniqid('draft-item');
        $form['product_form[title]'] = $title;
        $client->submit($form);
        self::assertResponseRedirects();
        $product = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Product::class)->findOneBy(['title' => $title]);
        self::assertSame(Statuses::Disabled, $product->getStatus());
        $client->request('GET', '/brand/products');
        self::assertSelectorTextContains('[role=status]', 'черновики');
        self::assertSelectorNotExists('form[action$="/publish"]');
        $client->request('POST', '/brand/products/'.$product->getId().'/publish');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/brand/team/invite');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/brand/payments/legal-entity/new');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/brand/payments');
        self::assertSelectorTextContains('[role=status]', 'владелец');
    }

    public function testAcceptedManagerCanPublishOnlyForInvitingBrand(): void
    {
        $client = self::createClient();
        [$owner, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'manager-inviter');
        $manager = UserFactory::withEmail(self::getContainer(), uniqid().'@example.org', ['ROLE_BRAND_MANAGER']);
        $client->loginUser($manager);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $foreign = (new Brand())->setTitle('Other')->setSlug(uniqid('other'));
        $em->persist($foreign);
        $em->persist((new BrandUser())->setBrand($brand)->setUser($manager)->setInvitedBy($owner)->setAcceptedAt(new \DateTimeImmutable()));
        $other = (new Product())->setBrand($foreign)->setTitle('Other');
        $own = (new Product())->setBrand($brand)->setTitle('Own')->setStatus(Statuses::Disabled);
        $em->persist($other);
        $em->persist($own);
        $em->flush();
        $crawler = $client->request('GET', '/brand/products');
        $client->submit($crawler->filter('form[action="/brand/products/'.$own->getId().'/publish"]')->form());
        self::assertResponseRedirects('/brand/products');
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->find(Product::class, $own->getId())->isPublished());
        $client->request('POST', '/brand/products/'.$other->getId().'/publish');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/brand/team/invite');
        self::assertResponseStatusCodeSame(403);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->remove($em->find(Product::class, $own->getId()));
        $em->flush();
    }

    public function testToggleTwiceSwitchesActiveDisabledActive(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        [$owner, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'product-owner');
        $client->loginUser($owner);

        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $product = (new Product())
            ->setTitle('Тестовый товар для тумблера публикации')
            ->setBrand($brand);
        $this->em->persist($product);
        $this->em->flush();
        $this->productId = $product->getId();

        // Дефолт трейта Status — Active, значит доступна кнопка «Снять с публикации».
        $crawler = $client->request('GET', '/brand/products');
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Снять с публикации')->form());
        $this->assertResponseRedirects('/brand/products');
        $client->followRedirect();
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $reloaded = $this->em->find(Product::class, $this->productId);
        $this->assertSame(Statuses::Disabled, $reloaded->getStatus());

        // Повторный клик возвращает в active — регресс А (TypeError на строковом setStatus).
        $crawler = $client->request('GET', '/brand/products');
        $this->assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Опубликовать')->form());
        $this->assertResponseRedirects('/brand/products');
        $client->followRedirect();
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $reloaded = $this->em->find(Product::class, $this->productId);
        $this->assertSame(Statuses::Active, $reloaded->getStatus());
    }
}
