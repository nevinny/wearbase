<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\NewsletterSubscriber;
use App\Entity\User;
use App\Service\MailingPreferences;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class CustomerRegistrationMailingTest extends DatabaseDependentWebTestCase
{
    public static function marketingChoices(): iterable
    {
        yield 'checkbox checked' => ['1', true];
        yield 'checkbox omitted' => [null, false];
        yield 'checkbox false' => ['0', false];
    }

    #[DataProvider('marketingChoices')]
    public function testCustomerRegistrationChoice(?string $marketing, bool $requested): void
    {
        $this->skipIfNoDatabase();
        $client = static::createClient();
        $page = $client->request('GET', '/register');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="registration_form[marketing]"]:not([checked]):not([required])');
        self::assertSelectorTextContains('label[for="registration_form_marketing"]', MailingPreferences::CUSTOMER_CONSENT);

        $email = uniqid('customer-optin-').'@example.org';
        $form = [
            'firstName' => 'Анна',
            'email' => $email,
            'plainPassword' => ['first' => 'Passw0rd!123', 'second' => 'Passw0rd!123'],
            'agreeTerms' => '1',
            '_token' => $page->filter('input[name="registration_form[_token]"]')->attr('value'),
        ];
        if ($marketing !== null) {
            $form['marketing'] = $marketing;
        }
        $client->request('POST', '/register', [
            'registration_form' => $form,
            'cf-turnstile-response' => 'dummy',
        ]);

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user);
        self::assertEmailHtmlBodyContains($mail, '/verify-email/'.$user->getEmailVerificationToken());

        $subscriber = $em->getRepository(NewsletterSubscriber::class)->findOneBy(['email' => $email]);
        if ($requested) {
            self::assertNotNull($subscriber);
            self::assertFalse($subscriber->isActive());
            self::assertSame('self_register', $subscriber->getSource());
            self::assertEmailHtmlBodyContains($mail, MailingPreferences::CUSTOMER_CONSENT);
            self::assertEmailHtmlBodyContains($mail, 'Перейти к подтверждению');
        } else {
            self::assertNull($subscriber);
            self::assertEmailHtmlBodyNotContains($mail, MailingPreferences::CUSTOMER_CONSENT);
            self::assertEmailHtmlBodyContains($mail, 'Подтвердить email');
        }
    }
}
