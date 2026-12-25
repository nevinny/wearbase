<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SubscriptionExpireCommand;
use App\Entity\Brand;
use App\Entity\Subscription;
use App\Entity\Tariff;
use App\Notification\NotificationDispatcher;
use App\Repository\BrandUserRepository;
use App\Repository\SubscriptionRepository;
use App\Service\SubscriptionFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

final class SubscriptionExpireCommandTest extends KernelTestCase
{
    public function testBoundaryRenewalCancellationAndFreeLimits(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $em->beginTransaction();
        try {
            $clock = new MockClock('yesterday midnight');
            $end = $clock->now();
            $factory = $c->get(SubscriptionFactory::class);
            $repo = $c->get(SubscriptionRepository::class);
            $paid = (new Tariff())->setCode(uniqid('paid'))->setName('Paid')->setPriceRub('100.00');
            $em->persist($paid);
            $brands = [];
            foreach (['free', 'paid', 'renewed', 'cancelled'] as $key) {
                $brand = (new Brand())->setTitle($key)->setSlug(uniqid($key));
                $em->persist($brand);
                $sub = $factory->createFreeTrial($brand);
                self::assertEquals($sub->getTrialEndsAt(), $sub->getCurrentPeriodEnd());
                $sub->setCurrentPeriodStart($end->modify('-1 day'))->setTrialEndsAt($end)->setCurrentPeriodEnd($end);
                if ($key !== 'free') {
                    $sub->setTariff($paid)->setStatus(Subscription::STATUS_ACTIVE);
                }
                if ($key === 'renewed') {
                    $sub->setCurrentPeriodEnd($end->modify('+1 month'));
                }
                if ($key === 'cancelled') {
                    $sub->setStatus(Subscription::STATUS_CANCELLED)->setCancelledAt($end);
                }
                $brands[$key] = $brand;
            }
            $em->flush();
            $before = $end->modify('-1 second');
            $trial = $repo->findActiveByBrand($brands['free'], $before);
            self::assertTrue($trial->isOnTrial($before));
            $trial->setTrialEndsAt(null);
            $em->flush();
            self::assertTrue($repo->findActiveByBrand($brands['free'], $before)->isOnTrial($before));
            self::assertEquals($end, $trial->getEffectiveEnd());
            self::assertFalse($trial->isActive($end));
            self::assertNull($repo->findActiveByBrand($brands['free'], $end));
            self::assertNull($repo->findActiveByBrand($brands['paid'], $end));
            self::assertTrue($repo->findActiveByBrand($brands['renewed'], $end)->isActive($end));
            self::assertSame($trial, $repo->findForCabinet($brands['free']));
            $tester = new CommandTester(new SubscriptionExpireCommand(
                $em, $c->get(NotificationDispatcher::class), $c->get(BrandUserRepository::class), $clock,
            ));
            self::assertSame(0, $tester->execute([]));
            $em->refresh($trial);
            self::assertSame(Subscription::STATUS_PAST_DUE, $trial->getStatus());
            self::assertSame($trial, $factory->createFreeTrial($brands['free']));
            self::assertSame(Tariff::CODE_FREE, $repo->findForCabinet($brands['free'])->getTariff()->getCode());
            self::assertSame(Subscription::STATUS_EXPIRED, $repo->findOneBy(['brand' => $brands['paid']])->getStatus());
            self::assertSame(Subscription::STATUS_CANCELLED, $factory->createFreeTrial($brands['cancelled'])->getStatus());
            self::assertSame(Subscription::STATUS_ACTIVE, $repo->findOneBy(['brand' => $brands['renewed']])->getStatus());
            self::assertSame(0, $tester->execute([]));
            self::assertStringContainsString('0 trials → past_due, 0 active → expired', $tester->getDisplay());
        } finally {
            $em->rollback();
        }
    }
}
