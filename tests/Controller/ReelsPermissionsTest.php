<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BrandImage;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\Entity\ReelsConsent;
use App\Service\Social\ReelsPermissions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReelsPermissionsTest extends WebTestCase
{
    public function testSpecificFilesOwnerAndRevocation(): void
    {
        $client = self::createClient();
        $container = self::getContainer();
        [$user, $brand] = UserFactory::brandOwnerWithBrand($container, 'reels-selection');
        [, $other] = UserFactory::brandOwnerWithBrand($container, 'reels-foreign');
        $user->setEmailVerifiedAt(new \DateTimeImmutable());
        $em = $container->get(EntityManagerInterface::class);
        $em->persist($own = (new Product())->setBrand($brand)->setTitle('Own'));
        $em->persist($foreign = (new Product())->setBrand($other)->setTitle('Foreign'));
        $files = [];
        try {
            for ($i = 0; $i < 7; ++$i) {
                $folder = $container->getParameter('kernel.project_dir').'/public_html/images/'.($i ? 'products' : 'brands');
                if (!is_dir($folder)) {
                    mkdir($folder, 0755, true);
                }
                $files[] = $path = tempnam($folder, 'reel');
                $pixel = imagecreatetruecolor(4, 4);
                imagefill($pixel, 0, 0, min($i, 5));
                imagepng($pixel, $path);
                $photo = $i ? (new ProductImage())->setProduct($i === 5 ? $foreign : $own) : (new BrandImage())->setBrand($brand);
                $em->persist($photo->setSlug(basename($path))->setPreview(basename($path)));
                if ($i === 5) {
                    $theirs = $photo;
                }
            }
            $em->flush();
            $foreignKey = $theirs->materialKey().':'.hash_file('sha256', $files[5]);
            copy($files[1], $files[6]);
            $client->loginUser($user);
            $em->clear();
            $page = $client->request('GET', '/brand/media');
            self::assertResponseIsSuccessful();
            $form = $page->filter('#reels-permission');
            $token = $form->filter('input[name="_token"]')->attr('value');
            $keys = $form->filter('input[name="materials[]"]')->each(static fn ($node) => $node->attr('value'));
            self::assertCount(5, $keys);
            $submit = static function (string $decision, array $keys, bool $confirm = true) use ($client, $token): void {
                $client->request('POST', '/brand/media/reels', ['_token'=>$token, 'materials'=>$keys, 'decision'=>$decision, 'confirm'=>$confirm]);
            };
            foreach ([[], [$keys[0]], [$keys[0], $keys[0]], [$keys[0], $foreignKey]] as $invalid) {
                $submit('grant', $invalid);
                self::assertResponseStatusCodeSame(422);
            }
            $submit('grant', $keys, false);
            self::assertResponseStatusCodeSame(422);
            $current = static function () use ($brand) {
                $c = self::getContainer();
                $fresh = $c->get(EntityManagerInterface::class)->find($brand::class, $brand->getId());

                return $c->get(ReelsPermissions::class)->current($fresh);
            };
            $submit('decline', []);
            self::assertResponseRedirects('/brand/media');
            self::assertNull($current());
            $submit('grant', array_slice($keys, 0, 2));
            self::assertResponseRedirects('/brand/media');
            self::assertCount(2, $current()->materials);
            $submit('revoke', []);
            self::assertNull($current());
            $submit('grant', $keys);
            self::assertCount(5, $current()->materials);
            self::assertSame($user->getId(), $current()->userId);
            self::assertSame(hash('sha256', ReelsConsent::TEXT), $current()->version);
            $result = ['prod_id'=>$brand->getId(), 'consent_id'=>$current()->getId(), 'external_id'=>'101',
                'url'=>'https://www.instagram.com/reel/demo/', 'metrics'=>['views'=>10, 'reach'=>0]];
            $report = static function (array $data) use ($client): void {
                $body = json_encode($data);
                $client->request('POST', '/api/v1/brands/reels/result', [], [], [
                    'HTTP_X_AGENT_TOKEN'=>$_ENV['AGENT_API_TOKEN'],
                    'HTTP_X_SIGNATURE'=>hash_hmac('sha256', $body, $_ENV['AGENT_API_SECRET']),
                    'CONTENT_TYPE'=>'application/json',
                ], $body);
            };
            $report($result);
            self::assertResponseIsSuccessful();
            $report(['metrics'=>[]] + $result);
            self::assertResponseIsSuccessful();
            $report(['external_id'=>'102'] + $result);
            self::assertResponseStatusCodeSame(422);
            $client->request('GET', '/brand/media');
            self::assertSelectorCount(1, '#reels a[href="https://www.instagram.com/reel/demo/"]');
            self::assertSelectorTextContains('#reels', 'Просмотры 10');
            self::assertSelectorTextContains('#reels', 'Охват 0');
            unlink($files[0]);
            self::assertNull($current());
            $submit('grant', $keys);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(4, self::getContainer()->get(EntityManagerInterface::class)
                ->getRepository(ReelsConsent::class)->count(['brandId' => $brand->getId()]));
        } finally {
            foreach (array_filter($files, 'is_file') as $file) {
                unlink($file);
            }
        }
    }
}
