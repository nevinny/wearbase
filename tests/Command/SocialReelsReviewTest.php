<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Brand;
use App\Entity\SocialChannel;
use App\Entity\SocialPost;
use App\Service\Social\ReelsSource;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SocialReelsReviewTest extends KernelTestCase
{
    public function testConsentAllowsOnlyCaseChangesInLinkedTitle(): void
    {
        $source = new ReelsSource(new MockHttpClient(), 'https://test.invalid', 'test', __DIR__);
        $brand = (new Brand())->setMirrorProdId(42)->setTitle('Ателье')->setSlug('atelier');
        $post = (new SocialPost())->setBrand($brand);
        $post->requestReview(7);
        $grant = ['prod_id' => 42, 'consent_id' => 7, 'slug' => 'atelier', 'title' => 'АТЕЛЬЕ'];
        self::assertTrue($source->allowed($post, [$grant]));
        foreach (['prod_id' => 43, 'consent_id' => 8, 'slug' => 'other', 'title' => 'Ателье 2'] as $key => $value) {
            self::assertFalse($source->allowed($post, [[$key => $value] + $grant]));
        }
    }

    public function testNoSchedulingBeforeReview(): void
    {
        $post = new SocialPost();
        $post->requestReview(1);
        self::assertNull($post->getScheduledAt());
        $this->expectException(\DomainException::class);
        $post->setStatus(SocialPost::STATUS_SCHEDULED);
    }

    public function testLocalRenderAndReview(): void
    {
        if (!getenv('TEST_REELS_RENDER')) {
            self::markTestSkipped('Opt-in local ffmpeg render');
        }
        self::bootKernel();
        $c = self::getContainer();
        $public = $c->getParameter('kernel.project_dir').'/public_html';
        $em = $c->get(EntityManagerInterface::class);
        $brand = (new Brand())->setMirrorProdId(556)->setSlug('atelier-demo')->setTitle('Ателье');
        $em->persist($brand);
        $channel = (new SocialChannel())->setPlatform('ig')->setEnabled(true);
        $em->persist($channel);
        $em->flush();
        $files = $materials = [];
        foreach ([0x862d3c, 0x184938, 0x32486d] as $index => $color) {
            $canvas = imagecreatetruecolor(800, 1000);
            imagefill($canvas, 0, 0, 0xf1eddf);
            imagefilledellipse($canvas, 400, 760, 540, 60, 0xe2dacf);
            imagesetthickness($canvas, 25);
            imagearc($canvas, 400, 430, 290, 370, 180, 360, $color);
            imagefilledpolygon($canvas, [165,410,635,410,675,745,125,745], $color);
            imagefilledrectangle($canvas, 370, 470, 430, 520, 0xeab665);
            ob_start();
            imagepng($canvas);
            $data = ob_get_clean();
            $uri = '/images/products/test-'.$index.'.png';
            $files[$uri] = $data;
            $materials['product:'.$index.':'.hash('sha256', $data)] = $uri;
        }
        $item = ['prod_id'=>556, 'slug'=>'atelier-demo', 'title'=>'АТЕЛЬЕ', 'consent_id'=>11, 'materials'=>$materials];
        $http = new MockHttpClient(static function ($method, $url) use ($files, $item) {
            $uri = parse_url($url, PHP_URL_PATH);

            return new MockResponse($files[$uri] ?? json_encode(['items'=>[$item]]));
        });
        $c->set(ReelsSource::class, new ReelsSource($http, 'https://test.invalid', 'test', $public));
        $tester = new CommandTester((new Application(self::$kernel))->find('app:social:generate'));
        $tester->execute(['--self-register'=>true, '--dry-run'=>true]);
        self::assertSame(0, $em->getRepository(SocialPost::class)->count(['brand'=>$brand]));
        $tester->execute(['--self-register'=>true]);
        $post = $em->getRepository(SocialPost::class)->findOneBy(['brand'=>$brand]);
        self::assertSame('generated', $post?->getStatus(), $post?->getLastError() ?? $tester->getDisplay());
        self::assertNull($post->getScheduledAt());
        self::assertFileExists($public.$post->getMediaPath());
        self::assertFileExists($public.$post->getCoverPath());
        $review = ['--review-reel'=>$post->getId(), '--editor'=>'test'];
        self::assertSame(1, $tester->execute($review + ['--approve-digest'=>'stale']));
        $digest = $c->get(ReelsSource::class)->digest($post);
        self::assertSame(0, $tester->execute($review + ['--approve-digest'=>$digest]));
        self::assertSame('qa_ok', $post->getStatus());
        self::assertNull($post->getScheduledAt());
        $tester->execute(['--self-register'=>true]);
        self::assertSame(1, $em->getRepository(SocialPost::class)->count(['brand'=>$brand]));
    }
}
