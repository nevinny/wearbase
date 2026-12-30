<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\ReferralRewardGrant;
use App\Entity\User;
use App\Service\Campaign\NewYearGifts;
use App\Service\Campaign\NewYearTracking;
use App\Service\WardrobeAiAllowance;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class NewYearGiftsTest extends AuthenticatedWebTestCase
{
    use ClockSensitiveTrait;

    public function testJanuaryBonusUsesMoscowDaysAndOnlyCountsAfterOrdinaryHints(): void
    {
        self::mockTime('2026-12-30 20:59:59 UTC');
        self::createClient();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $customer = UserFactory::withEmail($c, 'ny-gift@test.local', ['ROLE_CUSTOMER']);
        $gifts = $c->get(NewYearGifts::class);
        $allowance = $c->get(WardrobeAiAllowance::class);
        self::assertNull($gifts->greeting($customer));
        self::mockTime('2026-12-30 21:00:00 UTC');
        self::assertSame('customer', $gifts->greeting($customer));
        self::assertSame(30, $allowance->effectiveLimit($customer));

        self::mockTime('2026-12-31 21:00:00 UTC');
        self::assertSame(40, $allowance->effectiveLimit($customer));
        $tracking = $c->get(NewYearTracking::class);
        $token = $tracking->reserve($customer, 'customer');
        $tracking->sent($token, 'ny-gift-test');
        $tracking->record($token, 'gift');
        $bonusUses = static fn () => (int) $em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM campaign_event WHERE recipient_id=? AND kind='bonus_used'", [$tracking->recipient($token)['id']],
        );
        for ($i = 0; $i < 30; ++$i) {
            self::assertTrue($allowance->consume($customer));
        }
        self::assertSame(0, $bonusUses());
        for ($i = 0; $i < 10; ++$i) {
            self::assertTrue($allowance->consume($customer));
        }
        self::assertFalse($allowance->consume($customer));
        self::assertSame(1, $bonusUses());
        self::assertSame(0, $em->getRepository(ReferralRewardGrant::class)->count(['user' => $customer]));

        self::mockTime('2027-01-31 20:59:59 UTC');
        self::assertSame(40, $allowance->remainingToday($customer));
        $em->persist(new ReferralRewardGrant($customer, ReferralRewardGrant::ROLE_INVITER, ReferralRewardGrant::KIND_AI_QUOTA_BUMP, 25, 'ny-test-cap', 'test', null, new \DateTimeImmutable('+7 days')));
        $em->flush();
        self::assertSame(60, $allowance->effectiveLimit($customer));
        self::mockTime('2027-01-31 21:00:00 UTC');
        self::assertSame(55, $allowance->effectiveLimit($customer));
        self::assertNull($gifts->greeting($customer));
    }

    public function testReportScopesMetricsAndAllowsOnlyOwnedBrandSelection(): void
    {
        self::mockTime('2027-01-15 12:00 Europe/Moscow');
        $client = self::createClient();
        $c = self::getContainer();
        [$owner, $brand] = UserFactory::brandOwnerWithBrand($c, 'ny-owner');
        [, $second] = UserFactory::brandOwnerWithBrand($c, 'ny-second');
        [, $foreign] = UserFactory::brandOwnerWithBrand($c, 'ny-foreign');
        $em = $c->get(EntityManagerInterface::class);
        $em->persist((new BrandUser())->setUser($owner)->setBrand($second)->setRole(BrandUser::ROLE_OWNER)->setAcceptedAt(new \DateTimeImmutable()));
        $em->persist((new BrandModeration())->setBrand($second));
        $em->flush();
        $em->getConnection()->insert('brand_event_daily', ['brand_id' => $brand->getId(), 'event_type' => 'page_view', 'day' => '2027-01-14', 'cnt' => 23]);
        $ownerId = $owner->getId();
        $em->clear();
        $owner = $em->find(User::class, $ownerId);
        self::assertSame(30, $c->get(WardrobeAiAllowance::class)->effectiveLimit($owner));
        $client->loginUser($owner);
        $client->request('GET', '/brand/dashboard');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/account/new-year/brand"]');
        $client->request('GET', '/account/new-year/brand?brand='.$brand->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-metric="page_view"]', '23');
        self::assertSelectorCount(3, 'section ol li');
        $client->request('GET', '/account/new-year/brand?brand='.$second->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#brand-traffic');
        self::assertSelectorCount(3, 'section ol li');
        $client->request('GET', '/account/new-year/brand?brand='.$foreign->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testCustomerHasWardrobeGiftAndNoReportAccess(): void
    {
        self::mockTime('2027-01-01 12:00 Europe/Moscow');
        $client = self::createClient();
        $user = $this->loginAsCustomer($client);
        $client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('section', 'ИИ-подсказок');
        $client->request('GET', '/account/wardrobe');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Сегодня осталось 40 из 40', $client->getResponse()->getContent());
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(['greeting_view', 'wardrobe_open'], $db->fetchFirstColumn(
            'SELECT kind FROM campaign_account_event WHERE user_id=? ORDER BY kind', [$user->getId()],
        ));
        $client->request('GET', '/account/new-year/brand');
        self::assertResponseStatusCodeSame(404);
        self::mockTime('2027-02-01 12:00 Europe/Moscow');
        $client->request('GET', '/account/new-year/brand');
        self::assertResponseRedirects('/account');
    }
}
