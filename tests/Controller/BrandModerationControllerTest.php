<?php

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Service\BrandActionSigner;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BrandModerationControllerTest extends WebTestCase
{
    public function testSignedApprovalRequiresFreshFactsAndCannotRepeatDecision(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand = (new Brand())->setTitle('Approval')->setSlug(uniqid('approval'))->setStatus(Statuses::New)
            ->markOrigin('unknown', null, new \DateTime());
        $review = (new BrandModeration())->setBrand($brand)->setStatus(BrandModeration::STATUS_REVIEWED)->setIdentityMatch('confirmed');
        $em->persist($brand);
        $em->persist($review);
        $em->flush();
        $id = $brand->getId();
        $key = self::getContainer()->get(BrandActionSigner::class)->sign('approve', $id);
        $url = "/mod/brand-action?action=approve&id=$id&key=$key";
        $client->request('GET', $url);
        self::assertResponseStatusCodeSame(400);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $brand = $em->find(Brand::class, $id);
        self::assertSame('unknown', $brand->getOriginStatus());
        self::assertFalse($brand->isPublishPending());
        $link = (new BrandLink())->setLinkType('website')->setLinkUrl('https://brand.example');
        $brand->addLink($link)->setLogo('a.png')->setDescription('Шьём куртки')
            ->markNiche('in', null, new \DateTime())->markOrigin('ru', null, new \DateTime());
        $link->setSlug(uniqid('website'))->setTitle('Website');
        $em->persist($link);
        $em->flush();
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->find(Brand::class, $id)->isPublishPending());
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Решение уже принято', $client->getResponse()->getContent());
    }
}
