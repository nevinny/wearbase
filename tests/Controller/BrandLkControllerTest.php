<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration tests for the brand personal account area: /brand/*
 *
 * Security rules:
 *  - Guests → 302 redirect to /login  (no DB needed — security layer)
 *  - Regular customers → 403 Forbidden
 *  - Brand managers → 200 OK
 *
 * Run with: php bin/phpunit tests/Controller/BrandLkControllerTest.php
 */
class BrandLkControllerTest extends AuthenticatedWebTestCase
{
    // ── Access control: guests redirect (no DB needed) ────────────────────────

    #[DataProvider('brandPathsProvider')]
    public function testGuestIsRedirectedToLogin(string $path): void
    {
        $client = static::createClient();
        $client->request('GET', $path);

        $this->assertResponseRedirects('/login', 302, "Expected 302 for $path");
    }

    public static function brandPathsProvider(): iterable
    {
        yield 'brand dashboard' => ['/brand/dashboard'];
        yield 'brand profile'   => ['/brand/profile'];
        yield 'brand products'  => ['/brand/products'];
        yield 'brand orders'    => ['/brand/orders'];
        yield 'brand team'      => ['/brand/team'];
        yield 'brand media'     => ['/brand/media'];
        yield 'brand links'     => ['/brand/links'];
    }

    // ── Access control: customer gets 403 ────────────────────────────────────

    #[DataProvider('brandPathsProvider')]
    public function testCustomerCannotAccessBrandArea(string $path): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        $this->loginAsCustomer($client);
        $client->request('GET', $path);

        $this->assertResponseStatusCodeSame(403, "Expected 403 for customer at $path");
    }

    // ── Authenticated brand manager pages ─────────────────────────────────────

    public function testBrandDashboardLoads(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        $this->loginAsBrandOwnerWithBrand($client);
        $client->request('GET', '/brand/dashboard');

        $this->assertResponseIsSuccessful();
        // Brand LK использует компактный app.html.twig (без «WEARBASE» в шапке);
        // проверяем, что отрендерился именно дашборд бренда.
        $this->assertSelectorTextContains('body', 'Дашборд');
        self::assertSelectorExists('button[aria-controls="brand-navigation"][aria-expanded="false"]');
        self::assertSelectorExists('#brand-navigation a[href="/brand/media"]');
        self::assertSelectorExists('#brand-navigation a[href="/brand/notifications"]');
    }

    /**
     * Премодерация: пока карточка не опубликована, владелец видит явный баннер — иначе он ждёт
     * трафика с карточки, которой нет в каталоге (регистрация создаёт бренд в статусе new).
     */
    public function testDashboardWarnsWhenBrandIsNotPublished(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        [, $brand] = $this->loginAsBrandOwnerWithBrand($client);

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $brand->setStatus(\Nevinny\AdminCoreBundle\Enum\Statuses::New);

        // Баннер модерации рендерится только если у бренда есть заявка (brand_moderation() иначе null).
        $moderation = $em->getRepository(\App\Entity\BrandModeration::class)->findOneBy(['brand' => $brand]);
        if ($moderation === null) {
            $moderation = (new \App\Entity\BrandModeration())->setBrand($brand);
            $em->persist($moderation);
        }
        $moderation->setStatus(\App\Entity\BrandModeration::STATUS_QUEUED);
        $em->flush();

        $client->request('GET', '/brand/dashboard');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Карточка на проверке');
        self::assertSelectorExists('[data-readiness] progress[value="0"]');
        self::assertSelectorExists('[data-readiness] a[href="/brand/links"]');
    }

    public function testOwnerCanRequestEmailBeforeCompletingProfile(): void
    {
        $client = static::createClient();
        [$user, $brand] = UserFactory::brandOwnerWithBrand(static::getContainer(), 'parallel-onboarding');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $brand->setStatus(\Nevinny\AdminCoreBundle\Enum\Statuses::New);
        $em->persist((new \App\Entity\BrandModeration())->setBrand($brand));
        $em->flush();
        $client->loginUser($user);
        $client->request('GET', '/brand/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-readiness] a[href="/brand/links"]');
        self::assertSelectorExists('[data-readiness] form[method="post"][action="/verify-email/resend"]');
        self::assertEmailCount(0);
        $client->submitForm('Отправить письмо ещё раз');
        self::assertResponseRedirects('/brand/dashboard');
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $user = $em->find(\App\Entity\User::class, $user->getId());
        self::assertNotEmpty($user->getEmailVerificationToken());
        $client->request('GET', '/verify-email/'.$user->getEmailVerificationToken());
        self::assertResponseRedirects('/brand/dashboard');
        $client->followRedirect();
        self::assertSelectorNotExists('[data-readiness] form[action="/verify-email/resend"]');
        self::assertSelectorExists('[data-readiness] a[href="/brand/links"]');
    }

    public function testBrandProfileLoads(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        $this->loginAsBrandOwnerWithBrand($client);
        $client->request('GET', '/brand/profile');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }

    public function testBrandProductsLoads(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        $this->loginAsBrandOwnerWithBrand($client);
        $client->request('GET', '/brand/products');

        $this->assertResponseIsSuccessful();
    }

    public function testBrandOrdersLoads(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        $this->loginAsBrandOwnerWithBrand($client);
        $client->request('GET', '/brand/orders');

        $this->assertResponseIsSuccessful();
    }

    public function testBrandTeamLoads(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        [$owner] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'team-owner');
        $client->loginUser($owner);
        $client->request('GET', '/brand/team');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('input[name="email"]'); // invite form
    }

    public function testBrandNewProductFormLoads(): void
    {
        $this->skipIfNoDatabase();

        $client = static::createClient();
        $this->loginAsBrandOwnerWithBrand($client);
        $client->request('GET', '/brand/products/new');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }
}
