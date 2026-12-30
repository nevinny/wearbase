<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class MailingPreferencesControllerTest extends AuthenticatedWebTestCase
{
    use ClockSensitiveTrait;

    private const URL = '/account/mailing-preferences';

    public function testGreetingOptInIsExplicitScopedToTheCustomerAndIndependentOfTheirGift(): void
    {
        self::mockTime('2027-01-03 12:00 Europe/Moscow');
        $client = self::createClient();
        $client->request('POST', self::URL);
        self::assertResponseRedirects('/login');

        $user = UserFactory::withEmail(self::getContainer(), 'preferences-customer@example.org');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $em->flush();
        $client->loginUser($user);
        $client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(405);
        $page = $client->request('GET', '/account');
        self::assertSelectorCount(1, '#mailing-preferences');
        self::assertSelectorExists('section #mailing-preferences input[name="consent"]:not([checked])');
        self::assertSelectorExists('section a[href="/account/wardrobe"]');
        $data = ['action' => 'subscribe', '_token' => $page->filter('#mailing-preferences input[name="_token"]')->attr('value')];
        $client->request('POST', self::URL, ['_token' => 'invalid', 'consent' => '1'] + $data);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', self::URL, $data);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', self::URL, ['action' => 'other', 'consent' => '1'] + $data);
        self::assertResponseStatusCodeSame(400);
        $client->request('POST', self::URL, $data + [
            'consent' => '1', 'email' => 'foreign@example.org', 'source' => 'footer-subscribe', 'dashboard' => 'brand_dashboard',
        ]);
        self::assertResponseRedirects('/account', 303);
        self::assertEmailCount(0);
        $client->followRedirect();
        self::assertSelectorExists('#mailing-preferences button[value="unsubscribe"]');
        self::assertSelectorNotExists('section #mailing-preferences');
        self::assertSelectorExists('section a[href="/account/wardrobe"]');
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('new_year_2027', $db->fetchOne(
            'SELECT source FROM newsletter_subscriber WHERE email=? AND confirmed_at IS NOT NULL AND unsubscribed_at IS NULL',
            [$user->getEmail()],
        ));
        self::assertFalse($db->fetchOne("SELECT 1 FROM newsletter_subscriber WHERE email='foreign@example.org'"));
        $client->submitForm('Отписаться');
        self::assertResponseRedirects('/account', 303);
        $client->followRedirect();
        self::assertSelectorNotExists('section #mailing-preferences');
        self::assertSelectorTextContains('#mailing-preferences', 'Вы отписались');
        self::assertSelectorExists('section a[href="/account/wardrobe"]');
        $client->request('POST', self::URL, $data + ['consent' => '1']);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/account');
        self::assertSelectorTextContains('#mailing-preferences', 'Вы отписались');
    }

    public function testUnverifiedOwnerCanRequestAndCancelFromTheBrandDashboardAfterJanuary(): void
    {
        self::mockTime('2027-02-01 12:00 Europe/Moscow');
        $client = self::createClient();
        [$owner] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'preferences-owner');
        self::getContainer()->get(EntityManagerInterface::class)->refresh($owner);
        $client->loginUser($owner);
        $client->request('GET', '/brand/dashboard');
        self::assertSelectorNotExists('a[href="/account/new-year/brand"]');
        self::assertSelectorTextContains('#mailing-preferences', 'Письма для брендов');
        $client->submitForm('Получить письмо для подтверждения', ['consent' => '1']);
        self::assertResponseRedirects('/brand/dashboard', 303);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'To', $owner->getEmail());
        $client->followRedirect();
        self::assertSelectorTextContains('#mailing-preferences', 'Отправить ещё раз');
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('account', $db->fetchOne(
            'SELECT source FROM brand_marketing_consent WHERE email=? AND confirmed_at IS NULL AND unsubscribed_at IS NULL',
            [$owner->getEmail()],
        ));
        $client->submitForm('Отменить заявку');
        self::assertResponseRedirects('/brand/dashboard', 303);
        $client->followRedirect();
        self::assertSelectorNotExists('#mailing-preferences button[value="unsubscribe"]');
    }

    public function testChildHasNoMarketingControls(): void
    {
        $client = self::createClient();
        $child = UserFactory::withEmail(self::getContainer(), 'preferences-child@example.org');
        $child->setFamilyRole(User::FAMILY_ROLE_CHILD);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $client->loginUser($child);
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#mailing-preferences');
        $client->request('POST', self::URL, ['action' => 'subscribe', 'consent' => '1']);
        self::assertResponseStatusCodeSame(403);
    }
}
