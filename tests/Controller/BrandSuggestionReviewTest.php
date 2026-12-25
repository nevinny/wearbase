<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandAttribute;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use Doctrine\ORM\EntityManagerInterface;

final class BrandSuggestionReviewTest extends AuthenticatedWebTestCase
{
    public function testPartialReviewAndScope(): void
    {
        $client = self::createClient();
        [$owner, $brand] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'draft-review');
        [$other, $foreign] = UserFactory::brandOwnerWithBrand(self::getContainer(), 'draft-foreign');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $rows = [];
        foreach (['city' => 'Пермь', 'description' => 'Текст', 'link' => 'https://vk.com/atelier',
            'email' => 'late@atelier.example', 'style' => 'Классика', 'foundingYear' => '2012'] as $field => $value) {
            $rows[$field] = compact('field', 'value') + ['source' => 'https://atelier.example/', 'review' => true,
                'expires' => time() + ($field === 'email' ? -1 : 3600)];
        }
        $review = (new BrandModeration())->setBrand($brand);
        $review->setSuggestions($rows);
        $em->persist($review);
        $em->flush();
        $client->loginUser($owner);
        $page = $client->request('GET', '/brand/profile');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('late@atelier.example', $page->text());
        self::assertStringContainsString('https://atelier.example/', $page->text());
        $form = $page->filter('form[action$="/city"] button[value="accept"]')->form();
        $client->submit($form);
        self::assertResponseRedirects('/brand/profile');
        $page = $client->followRedirect();
        self::assertCount(0, $page->filter('form[action$="/city"]'));
        $client->submit($form);
        self::assertResponseStatusCodeSame(404);
        $client->submit($page->filter('form[action$="/description"] button[value="skip"]')->form());
        $page = $client->followRedirect();
        self::assertCount(0, $page->filter('form[action$="/description"]'));
        $client->submit($page->filter('form[action$="/foundingYear"] button[value="edit"]')->form(), ['value' => '2013']);
        $page = $client->followRedirect();
        $client->submit($page->filter('form[action$="/style"] button[value="accept"]')->form());
        $page = $client->request('GET', '/brand/links');
        $link = $page->filter('form[action$="/link"] button[value="accept"]')->form();
        $client->submit($link);
        self::assertResponseRedirects('/brand/links');
        $client->submit($link);
        self::assertResponseStatusCodeSame(404);
        $client->loginUser($other);
        $client->submit($form);
        self::assertResponseStatusCodeSame(403);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $saved = $em->find(Brand::class, $brand->getId());
        self::assertSame('Пермь', $saved->getCity());
        self::assertSame('2013', $saved->getFoundingYear());
        self::assertNull($saved->getDescription());
        self::assertSame(1, $em->getRepository(BrandAttribute::class)->count(['brand' => $saved, 'provenance' => 'owner']));
        self::assertSame(1, $em->getRepository(BrandLink::class)->count(['brand' => $saved]));
        self::assertNull($em->find(Brand::class, $foreign->getId())->getCity());
    }
}
