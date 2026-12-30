<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\NewsletterSubscriber;
use App\Entity\User;
use App\Service\MailingPreferences;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CombinedMailingVerificationTest extends WebTestCase
{
    public static function choices(): iterable
    {
        yield 'brand subscription' => [true, true];
        yield 'customer subscription' => [false, true];
        yield 'brand email only' => [true, false];
        yield 'customer email only' => [false, false];
    }

    #[DataProvider('choices')]
    public function testCombinedVerification(bool $brand, bool $subscribe): void
    {
        $client = self::createClient();
        $c = self::getContainer();
        $id = uniqid('combined-');
        $user = $brand ? UserFactory::brandOwnerWithBrand($c, $id)[0] : UserFactory::withEmail($c, $id.'@example.org');
        $em = $c->get(EntityManagerInterface::class);
        $em->refresh($user);
        $db = $em->getConnection();
        $table = $brand ? 'brand_marketing_consent' : 'newsletter_subscriber';
        $row = fn () => $db->fetchAssociative("SELECT * FROM $table WHERE email=?", [$user->getEmail()]);
        self::assertTrue($c->get(MailingPreferences::class)->sendVerification($user, $brand, 'self_register'));
        self::assertNotNull($row()['verification_sent_at']);
        $link = '/verify-email/'.$user->getEmailVerificationToken();
        if (!$brand) {
            $client->request('GET', '/newsletter/confirm/'.$row()['confirm_token']);
            self::assertNull($row()['confirmed_at']);
        }
        $client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form', $row()['consent_text']);
        self::assertNull($row()['confirmed_at']);
        $client->request('POST', $link, ['choice' => 'subscribe']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($row()['confirmed_at']);
        $client->request('GET', $link);
        $client->submitForm($subscribe ? 'Подтвердить email и подписаться' : 'Подтвердить только email');
        self::assertResponseRedirects('/login');
        self::assertSame($subscribe, $row()['confirmed_at'] !== null);
        self::assertSame(!$subscribe, $row()['unsubscribed_at'] !== null);
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $user->getId())->isEmailVerified());
        $client->request('GET', $link);
        self::assertResponseRedirects('/login');
        self::assertSame($subscribe, $row()['confirmed_at'] !== null);
    }

    public function testResendRotatesThePairAndExpiredConsentNeverActivates(): void
    {
        $client = self::createClient();
        $c = self::getContainer();
        $user = UserFactory::withEmail($c, 'combined-expiry@example.org');
        $mailing = $c->get(MailingPreferences::class);
        self::assertTrue($mailing->sendVerification($user, false, 'self_register'));
        $old = $user->getEmailVerificationToken();
        self::assertTrue($mailing->resend($user));
        $new = $user->getEmailVerificationToken();
        self::assertNotSame($old, $new);
        $client->request('GET', '/verify-email/'.$old);
        self::assertResponseRedirects('/login');
        $page = $client->request('GET', '/verify-email/'.$new);
        $csrf = $page->filter('main input[name="_token"]')->attr('value');
        $db = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $db->update('newsletter_subscriber', ['requested_at' => '2020-01-01 01:00:00'], ['email' => $user->getEmail()]);
        $client->request('POST', '/verify-email/'.$new, ['choice' => 'subscribe', '_token' => $csrf]);
        self::assertResponseRedirects('/login');
        self::assertNull($db->fetchOne('SELECT confirmed_at FROM newsletter_subscriber WHERE email=?', [$user->getEmail()]));
    }

    public function testLegacyConfirmationCannotReverseAnUnsubscribe(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $subscriber = (new NewsletterSubscriber())->setEmail('legacy-unsubscribe@example.org');
        $em->persist($subscriber);
        $em->flush();
        $link = '/newsletter/confirm/'.$subscriber->getConfirmToken();
        $client->request('GET', $link);
        $client->request('GET', '/newsletter/unsubscribe/'.$subscriber->getUnsubscribeToken());
        $client->request('GET', $link);
        $saved = self::getContainer()->get(EntityManagerInterface::class)->find(NewsletterSubscriber::class, $subscriber->getId());
        self::assertTrue($saved->isConfirmed());
        self::assertNotNull($saved->getUnsubscribedAt());
        self::assertFalse($saved->isActive());
    }
}
