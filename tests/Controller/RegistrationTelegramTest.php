<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\User;
use App\EventListener\AdminTelegramSubscriber;
use App\Notification\AdminNotifier;
use App\Notification\RegistrationTelegram;
use App\Notification\TelegramNotifier;
use App\Service\BrandActionSigner;
use App\Service\SubscriptionFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

final class RegistrationTelegramTest extends WebTestCase
{
    public function testSignupAndVerdictUpdateOneMessageAndInvalidateOldActions(): void
    {
        $client = self::createClient();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $calls = [];
        $http = new MockHttpClient(function ($method, $url, $options) use (&$calls) {
            $calls[] = [basename($url), json_decode($options['body'], true)];
            return new MockResponse('{"ok":true,"result":{"message_id":123}}');
        });
        $admin = new AdminNotifier(new TelegramNotifier($http, 'fake', new NullLogger()), new RequestStack(), 'test');
        $messages = new RegistrationTelegram($admin, $em, $c->get(BrandActionSigner::class), $c->get('router'), 600);
        $subscriber = new AdminTelegramSubscriber($admin, $messages);
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $subscriber);
        $brand = (new Brand())->setTitle('Atelier')->setSlug('atelier-notification')->setStatus(Statuses::New);
        $user = (new User())->setEmail('owner@atelier.example')->setPassword('fake');
        $review = (new BrandModeration())->setBrand($brand);
        $member = (new BrandUser())->setBrand($brand)->setUser($user)->setRole('owner')->setAcceptedAt(new \DateTimeImmutable());
        foreach ([$user, $brand, $member, $review] as $entity) {
            $em->persist($entity);
        }
        $c->get(SubscriptionFactory::class)->createFreeTrial($brand);
        $em->flush();
        $messages->flush();
        self::assertSame(['sendMessage'], array_column($calls, 0));
        self::assertStringContainsString('free', $calls[0][1]['text']);
        $review->setStatus('reviewed');
        $em->flush();
        $messages->flush();
        $messages->sync($review->getId());
        self::assertSame(['sendMessage', 'editMessageText', 'editMessageText'], array_column($calls, 0));
        self::assertSame(123, $calls[2][1]['message_id']);
        $buttons = $calls[2][1]['reply_markup']['inline_keyboard'];
        self::assertCount(6, $buttons);
        $client->request('GET', $buttons[2][0]['url']);
        self::assertResponseIsSuccessful();
        $client->request('GET', $buttons[5][0]['url']);
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', $buttons[2][0]['url']);
        self::assertResponseStatusCodeSame(400);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('queued', $em->find(BrandModeration::class, $review->getId())->getStatus());
        self::assertSame(Statuses::New, $em->find(Brand::class, $brand->getId())->getStatus());
    }
}
