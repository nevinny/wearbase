<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\LandingLead;

/**
 * Форма сбора лидов `landing_lead` (POST /landing/lead) — общая для трёх лендингов.
 * На `for-brands` она спрашивает название бренда и ссылку (квалификация, sales_offer.md §11),
 * на no-marketplace / marketplace-fees — по-прежнему только email.
 *
 * Run: php -d memory_limit=512M bin/phpunit --filter LandingLead
 */
class LandingLeadControllerTest extends DatabaseDependentWebTestCase
{
    private array $fixtureEmails = [];

    protected function tearDown(): void
    {
        if ($this->fixtureEmails !== []) {
            $em = static::getContainer()->get('doctrine.orm.entity_manager');
            $repo = $em->getRepository(LandingLead::class);
            foreach ($this->fixtureEmails as $email) {
                if (($lead = $repo->findOneBy(['email' => $email])) !== null) {
                    $em->remove($lead);
                }
            }
            $em->flush();
            $this->fixtureEmails = [];
        }
        parent::tearDown();
    }

    public function testForBrandsFormAsksBrandNameAndWebsite(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $crawler = $client->request('GET', '/ru/for-brands');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[action*="/landing/lead"] input[name="brand_name"][required]');
        $this->assertSelectorExists('form[action*="/landing/lead"] input[name="website"]');
        $this->assertSelectorExists('input[name="marketing"]:not([required]):not([checked])');
        $this->assertCount(1, $crawler->filter('form[action*="/landing/lead"] input[name="source"][value="for-brands"]'));
    }

    public function testBrandMarketingRequiresExplicitConfirmationAndCanBeRevoked(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2))]);
        $email = 'opt-in-' . uniqid() . '@example.com';
        $this->fixtureEmails[] = $email;
        $row = static fn () => static::getContainer()->get('doctrine')->getConnection()->fetchAssociative(
            'SELECT * FROM brand_marketing_consent WHERE email = ?', [$email],
        );
        foreach ([false, true] as $optIn) {
            $page = $client->request('GET', '/ru/for-brands');
            $client->submit($page->filter('form[action="/landing/lead"]')->form([
                'brand_name' => 'Бренд', 'email' => $email, 'marketing' => $optIn,
            ]));
            if (!$optIn) {
                self::assertFalse($row());
            }
        }

        $this->assertEmailCount(1);
        $mail = $this->getMailerMessage();
        $this->assertEmailAddressContains($mail, 'To', $email);
        self::assertSame(1, preg_match('~href="https://wearbase\.ru(/ru/for-brands/marketing/confirm/[a-f0-9]{64})"~', $mail->getHtmlBody(), $matches));
        $path = $matches[1];
        $page = $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertNull($row()['confirmed_at']);
        self::assertSame('for-brands', $row()['source']);
        self::assertSame(hash('sha256', basename($path)), $row()['confirmation_hash']);
        self::assertSelectorTextContains('main', $row()['consent_text']);
        $form = $page->selectButton('Подтвердить подписку')->form();
        $client->request('POST', $path, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($row()['confirmed_at']);
        $client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertNotNull($row()['confirmed_at']);
        self::assertNull($row()['confirmation_hash']);
        $link = $client->getCrawler()->selectLink('Отписаться')->link();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(410);
        $client->click($link);
        self::assertNull($row()['unsubscribed_at']);
        $client->submitForm('Отписаться');
        self::assertResponseIsSuccessful();
        self::assertNotNull($row()['unsubscribed_at']);
    }

    public function testReportRequestIsSeparateFromPaidPlacement(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();
        $client->request('GET', '/ru/for-brands');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#brand-report', '28 полных дней');
        $this->assertSelectorExists('#brand-report a[href^="mailto:hello@mail.wearbase.ru?"]');
        $this->assertSelectorExists('#brand-report a[href="/ru/for-brands/placement"]');
        $this->assertSelectorNotExists('#brand-report form');

        $client->request('GET', '/en/for-brands');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#brand-report');
    }

    public function testForBrandsLeadStoresBrandNameAndWebsite(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $email = 'lead-brand-' . uniqid() . '@example.com';
        $this->fixtureEmails[] = $email;

        $crawler = $client->request('GET', '/ru/for-brands');
        $client->submit($crawler->filter('form[action*="/landing/lead"]')->form([
            'brand_name' => 'Тестовый Бренд',
            'email' => $email,
            'website' => 'instagram.com/testbrand',
        ]));

        $this->assertResponseStatusCodeSame(302);

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $lead = $em->getRepository(LandingLead::class)->findOneBy(['email' => $email]);
        $this->assertNotNull($lead);
        $this->assertSame('for-brands', $lead->getSource());
        $this->assertSame('Тестовый Бренд', $lead->getBrandName());
        $this->assertSame('instagram.com/testbrand', $lead->getWebsite());
    }

    public function testEmailOnlyLeadStillAccepted(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $email = 'lead-plain-' . uniqid() . '@example.com';
        $this->fixtureEmails[] = $email;

        $crawler = $client->request('GET', '/ru/without-marketplaces');
        $client->submit($crawler->filter('form[action*="/landing/lead"]')->form(['email' => $email]));

        $this->assertResponseStatusCodeSame(302);

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $lead = $em->getRepository(LandingLead::class)->findOneBy(['email' => $email]);
        $this->assertNotNull($lead);
        $this->assertSame('no-marketplace', $lead->getSource());
        $this->assertNull($lead->getBrandName());
    }

    public function testRepeatLeadFillsMissingBrandName(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $email = 'lead-repeat-' . uniqid() . '@example.com';
        $this->fixtureEmails[] = $email;

        $crawler = $client->request('GET', '/ru/without-marketplaces');
        $client->submit($crawler->filter('form[action*="/landing/lead"]')->form(['email' => $email]));

        $crawler = $client->request('GET', '/ru/for-brands');
        $client->submit($crawler->filter('form[action*="/landing/lead"]')->form([
            'brand_name' => 'Дозаполненный Бренд',
            'email' => $email,
            'website' => 'example.com',
        ]));

        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();
        $leads = $em->getRepository(LandingLead::class)->findBy(['email' => $email]);
        $this->assertCount(1, $leads, 'Повторная заявка не должна создавать второй лид');
        $this->assertSame('Дозаполненный Бренд', $leads[0]->getBrandName());
        $this->assertSame('example.com', $leads[0]->getWebsite());
    }

    public function testHeroCtaLeadsToBrandRegistration(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $client->request('GET', '/ru/for-brands');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('a[href*="/register?brand=1"]');
        $this->assertSelectorTextContains('a[href="/ru/for-brands/placement?via=for-brands"]', '5 000 ₽ разово');
        $this->assertStringNotContainsString('покупателей ежемесячно', (string) $client->getResponse()->getContent());
    }

    public function testLeadGetsWelcomeEmailWithRegistrationLink(): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();

        $email = 'lead-welcome-' . uniqid() . '@example.com';
        $this->fixtureEmails[] = $email;

        $crawler = $client->request('GET', '/ru/for-brands');
        $client->submit($crawler->filter('form[action*="/landing/lead"]')->form([
            'brand_name' => 'Бренд Автоответа',
            'email' => $email,
        ]));

        // Два письма: админу (new_lead) и самому лиду (lead_welcome).
        $this->assertEmailCount(2);
        $toLead = null;
        foreach ($this->getMailerMessages() as $message) {
            if ($message->getTo() !== [] && $message->getTo()[0]->getAddress() === $email) {
                $toLead = $message;
            }
        }
        $this->assertNotNull($toLead, 'Лид должен получить автоответ');
        $body = $toLead->getHtmlBody();
        $this->assertStringContainsString('/register?brand=1', $body);
        $this->assertStringContainsString('Бренд Автоответа', $body);
    }
}
