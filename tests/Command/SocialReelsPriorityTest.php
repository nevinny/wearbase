<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Brand;
use App\Entity\SocialChannel;
use App\Entity\SocialPost;
use App\Service\Social\ReelsSource;
use App\Service\Social\SocialPlanner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SocialReelsPriorityTest extends KernelTestCase
{
    public function testFreeSlotsAndPreviousAttempts(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $em = $c->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            $db->executeStatement("UPDATE social_channel SET enabled=0 WHERE platform='ig'");
            $channel = (new SocialChannel())->setPlatform('ig')->setEnabled(true);
            $em->persist($channel);
            $em->flush();
            $start = new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Moscow'));
            $planner = $c->get(SocialPlanner::class);
            $calendar = $planner->galleryCalendar($channel, $start);
            [, $normal] = $planner->reserveGallerySlot($calendar, $start, 2, false, true);
            self::assertEquals($start->setTime(13, 0), $normal);
            [, $second] = $planner->reserveGallerySlot($calendar, $start, 2, true, true);
            self::assertEquals($start->setTime(18, 0), $second);
            $items = $posts = [];
            $http = new MockHttpClient(static function () use (&$items) {
                return new MockResponse(json_encode(['items'=>$items]));
            });
            $source = new ReelsSource($http, 'https://test.invalid', 'test', __DIR__);
            $c->set(ReelsSource::class, $source);
            foreach (['published', 'publish_failed', 'first', 'second'] as $index => $kind) {
                $prod = 8500 + $index;
                $brand = (new Brand())->setMirrorProdId($prod)->setTitle($kind)->setSlug('slot-'.$kind);
                $em->persist($brand);
                $post = (new SocialPost())->setChannel($channel)->setBrand($brand)->setRubric('brand_reels')
                    ->setCaption($kind)->setMediaType('reels')->setMediaPath('/'.basename(__FILE__))->setCoverPath('/'.basename(__FILE__));
                $post->requestReview($prod);
                $post->setStatus('generated');
                $post->approveReel('test', $source->digest($post));
                $items[] = ['prod_id'=>$prod, 'consent_id'=>$prod, 'title'=>$kind, 'slug'=>$brand->getSlug()];
                $posts[$kind] = $post;
                $em->persist($post);
                if ($index < 2) {
                    $em->persist((new SocialPost())->setChannel($channel)->setBrand($brand)->setRubric('brand_reels')
                        ->setPublishAttempts(1)->setStatus($kind));
                }
            }
            foreach ([13, 18] as $time) {
                $em->persist($old = (new SocialPost())->setChannel($channel)->setMediaType('reels')->setStatus('scheduled')
                    ->setScheduledAt(\DateTime::createFromImmutable($start->setTime($time, 0))));
            }
            $em->persist((new SocialPost())->setChannel($channel)->setMediaType('reels')->setStatus('scheduled')
                ->setScheduledAt(\DateTime::createFromImmutable($start->modify('+1 day')->setTime(14, 0))));
            $em->flush();
            $tester = new CommandTester((new Application(self::$kernel))->find('app:social:enqueue-brand-gallery'));
            $tester->execute(['--platform'=>'ig', '--dry-run'=>true]);
            self::assertStringContainsString('[dry-run]', $tester->getDisplay());
            self::assertNull($posts['first']->getScheduledAt());
            for ($i = 0; $i < 2; ++$i) {
                $tester->execute(['--platform'=>'ig']);
                $tester->assertCommandIsSuccessful();
                self::assertNull($posts['published']->getScheduledAt());
                self::assertNull($posts['publish_failed']->getScheduledAt());
                self::assertEquals($start->modify('+1 day')->setTime(18, 0), $posts['first']->getScheduledAt());
                self::assertEquals($start->modify('+2 days')->setTime(13, 0), $posts['second']->getScheduledAt());
                self::assertEquals($start->setTime(18, 0), $old->getScheduledAt());
            }
        } finally {
            $db->rollBack();
        }
    }
}
