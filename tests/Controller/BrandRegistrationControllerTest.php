<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\Subscription;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use App\Entity\User;
use App\Service\BrandReportInbox;

/**
 * Самостоятельная регистрация бренда `/register?brand=1` — главный путь в ЛК с лендинга
 * for-brands (sales_offer.md §11.2-bis).
 *
 * Регрессия 2026-07-26: отдавала 500. SubscriptionFactory::createFreeTrial() искал активную
 * подписку по ещё не сброшенному в БД Brand → Doctrine ORMInvalidArgumentException
 * («Binding entities to query parameters only allowed for entities that have an identifier»).
 * Тест держит весь путь: аккаунт + бренд + связь владельца + free-trial.
 */
class BrandRegistrationControllerTest extends DatabaseDependentWebTestCase
{
    public function testOnlyBrandSignupOffersOptionalPlacementBeforeEnteringData(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();
        $client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="brand_registration_form[sourceUrl]"]');
        $this->assertSelectorNotExists('a[href*="/for-brands/placement"]');

        $page = $client->request('GET', '/register?brand=1');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form input[name="brand_registration_form[brandTitle]"]');
        $this->assertSelectorExists('form input[name="brand_registration_form[marketing]"]:not([checked]):not([required])');
        $link = $page->selectLink('Оформление под ключ за 5 000 ₽ разово')->link();
        $this->assertStringEndsWith('/ru/for-brands/placement?via=brand-registration', $link->getUri());
        $client->click($link);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#lead-form form[action$="/placement/lead"]');
    }

    public static function sources(): iterable
    {
        yield ['atelier.example', 'https://atelier.example', 'website'];
        yield ['https://vk.com/atelier', 'https://vk.com/atelier', 'vk'];
        yield ['javascript:alert(1)', null, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sources')]
    public function testOptionalSource(string $input, ?string $url, ?string $type): void
    {
        $client = self::createClient();
        $page = $client->request('GET', '/register?brand=1');
        $title = uniqid('Atelier');
        $payload = ['brand_registration_form' => [
            'brandTitle' => $title, 'sourceUrl' => $input, 'firstName' => 'Анна',
            'email' => $title.'@example.org', 'agreeTerms' => '1',
            'plainPassword' => ['first' => 'Passw0rd!123', 'second' => 'Passw0rd!123'],
            '_token' => $page->filter('input[name="brand_registration_form[_token]"]')->attr('value'),
        ], 'cf-turnstile-response' => 'dummy'];
        $client->request('POST', '/register?brand=1', $payload);
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $brand = $em->getRepository(\App\Entity\Brand::class)->findOneBy(['title' => $title]);
        if ($url === null) {
            self::assertNull($brand);
            return;
        }
        self::assertResponseRedirects();
        $source = $brand->getLinks()->first();
        self::assertSame($url, $source->getLinkUrl());
        self::assertSame($type, $source->getLinkType());
        self::assertTrue($em->getRepository(\App\Entity\BrandDatapoint::class)->isOwnerProvenance($brand, 'brand_link', $source->getId(), 'url'));
        $client->request('POST', '/register?brand=1', $payload);
        self::assertSame(1, $em->getRepository(\App\Entity\Brand::class)->count(['title' => $title]));
    }

    public function testBrandRegistrationCreatesAccountBrandAndTrial(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $crawler = $client->request('GET', '/register?brand=1');
        $this->assertResponseIsSuccessful();

        $email = 'brand-reg-' . uniqid() . '@example.com';
        $client->request('POST', '/register?brand=1', [
            'brand_registration_form' => [
                'brandTitle' => 'Регистрационный Бренд',
                'firstName' => 'Иван',
                'email' => $email,
                'plainPassword' => ['first' => 'Passw0rd!123', 'second' => 'Passw0rd!123'],
                'agreeTerms' => '1',
                'marketing' => '1',
                '_token' => $crawler->filter('input[name="brand_registration_form[_token]"]')->attr('value'),
            ],
            // Turnstile рендерится JS-виджетом: в тесте поле отправляем вручную
            // (dummy-ключи в .env.test — always-pass).
            'cf-turnstile-response' => 'dummy',
        ]);

        $this->assertResponseStatusCodeSame(302, 'После регистрации пользователь логинится и редиректится');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertEmailHtmlBodyContains($mail, BrandReportInbox::CONSENT);
        self::assertEmailHtmlBodyContains($mail, 'Перейти к подтверждению');

        $em = static::getContainer()->get('doctrine.orm.entity_manager');

        $consent = $em->getConnection()->fetchAssociative('SELECT * FROM brand_marketing_consent WHERE email = ?', [$email]);
        self::assertSame('self_register', $consent['source']);
        self::assertNull($consent['confirmed_at']);
        self::assertNotEmpty($consent['confirmation_hash']);

        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);
        $this->assertNotNull($user, 'Аккаунт бренда должен создаваться');
        $this->assertContains('ROLE_BRAND_MANAGER', $user->getRoles());
        self::assertEmailHtmlBodyContains($mail, '/verify-email/'.$user->getEmailVerificationToken());

        $link = $em->getRepository(BrandUser::class)->findOneBy(['user' => $user]);
        $this->assertNotNull($link, 'Владелец должен быть привязан к бренду');
        $this->assertSame(BrandUser::ROLE_OWNER, $link->getRole());
        $this->assertSame('Регистрационный Бренд', $link->getBrand()->getTitle());

        self::assertCount(0, $link->getBrand()->getLinks());
        // Премодерация: карточка не должна попадать в каталог/sitemap по факту регистрации —
        // иначе бренд с одним названием минует ниша-гейт и origin-гейт.
        $this->assertSame(Statuses::New, $link->getBrand()->getStatus(), 'Новый бренд публикуется только после модерации');
        $this->assertFalse($link->getBrand()->isPublished());

        $subscription = $em->getRepository(Subscription::class)->findOneBy(['brand' => $link->getBrand()]);
        $this->assertNotNull($subscription, 'Должна создаваться free-trial подписка');
        $this->assertSame(Subscription::STATUS_TRIAL, $subscription->getStatus());

        // Премодерация (MVP авто-модерации самрег-брендов): заявка встаёт в очередь сразу.
        $moderation = $em->getRepository(BrandModeration::class)->findOneBy(['brand' => $link->getBrand()]);
        $this->assertNotNull($moderation, 'Регистрация бренда должна ставить заявку в очередь премодерации');
        $this->assertSame(BrandModeration::STATUS_QUEUED, $moderation->getStatus());
        $this->assertSame(BrandModeration::SOURCE_SELF_REGISTER, $moderation->getSource());
    }
}
