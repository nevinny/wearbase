<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Notification\EmailNotifier;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EmailVerificationControllerTest extends WebTestCase
{
    public static function sessions(): iterable
    {
        yield 'brand' => ['ROLE_BRAND_MANAGER', 'same', '/brand/dashboard'];
        yield 'buyer' => ['ROLE_CUSTOMER', 'same', '/account'];
        yield 'new browser' => ['ROLE_BRAND_MANAGER', 'none', '/login'];
        yield 'other user' => ['ROLE_BRAND_MANAGER', 'other', '/account'];
    }

    #[DataProvider('sessions')]
    public function testVerification(string $role, string $session, string $redirect): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $token = bin2hex(random_bytes(16));
        $owner = UserFactory::withEmail(self::getContainer(), $token.'@example.org', [$role]);
        $owner->setEmailVerificationToken($token);
        $em->flush();
        if ($session !== 'none') {
            $client->loginUser($session === 'same' ? $owner : UserFactory::withEmail(self::getContainer(), 'second@example.org', ['ROLE_CUSTOMER']));
        }
        $client->request('GET', '/verify-email/'.$token);
        self::assertResponseRedirects($redirect);
        $em->clear();
        self::assertSame($session !== 'other', $em->find(User::class, $owner->getId())->isEmailVerified());
        if ($session !== 'other') {
            $client->request('GET', '/verify-email/'.$token);
            self::assertResponseRedirects('/login');
        }
    }

    public function testResendFailurePreservesExistingToken(): void
    {
        $client = self::createClient();
        $owner = UserFactory::withEmail(self::getContainer(), 'resend@example.org', ['ROLE_BRAND_MANAGER']);
        $owner->setEmailVerificationToken('previous');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
        $mail = $this->createMock(EmailNotifier::class);
        $mail->expects(self::once())->method('send')->willReturn(false);
        self::getContainer()->set(EmailNotifier::class, $mail);
        $client->loginUser($owner);
        $client->request('GET', '/verify-email/resend');
        self::assertResponseRedirects('/brand/dashboard');
        $em->clear();
        self::assertSame('previous', $em->find(User::class, $owner->getId())->getEmailVerificationToken());
    }
}
