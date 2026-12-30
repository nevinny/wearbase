<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\Brand;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Entity\Product;
use App\Entity\ProductVariant;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Агент-API премодерации (/api/v1/moderation/*). Аутентификация — X-Agent-Token
 * (см. BrandIngestController::authorize), тот же паттерн, что у revalidation-queue.
 */
class BrandModerationApiTest extends WebTestCase
{
    private const TOKEN  = 'test-agent-token';
    private const SECRET = 'test-agent-secret';

    public function testOwnerChangesCoalesceAndRejectStaleResponses(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        [$user, $brand] = \App\Tests\Controller\UserFactory::brandOwnerWithBrand(self::getContainer(), 'debounce');
        $review = (new BrandModeration())->setBrand($brand)->setStatus('reviewed');
        $em->persist($review);
        $em->flush();
        $brand->setCity('Москва');
        $em->flush();
        self::assertNull($review->getStateHash());
        $client->loginUser($user);
        for ($i = 0; $i < 10; ++$i) {
            $brand->setDescription('Изменение '.$i);
            $em->flush();
            $hashes[] = $review->getStateHash();
        }
        self::assertCount(10, array_unique($hashes));
        $queue = fn () => array_filter($em->getRepository(BrandModeration::class)->findQueued(100),
            fn ($m) => $m->getId() === $review->getId());
        self::assertCount(0, $queue());
        $em->getConnection()->update('brand_moderation', ['settle_after' => null], ['id' => $review->getId()]);
        $em->clear();
        self::assertCount(1, $queue());
        $client->getCookieJar()->clear();
        $payload = fn ($hash) => json_encode(['slug' => $brand->getSlug(), 'state_hash' => $hash, 'verdict' => 'publish'], JSON_THROW_ON_ERROR);
        $this->postVerdict($client, $payload($hashes[0]));
        self::assertResponseStatusCodeSame(409);
        $this->postVerdict($client, $payload(end($hashes)));
        self::assertResponseIsSuccessful();
        $this->postVerdict($client, $payload(end($hashes)));
        self::assertResponseStatusCodeSame(409);
        self::assertSame(1, $em->getConnection()->fetchOne('SELECT analyze_attempts FROM brand_moderation WHERE id=?', [$review->getId()]));
    }

    public function testPricesAreCountedOncePerProductRegardlessOfStock(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $expected = [];
        // Обезличенный срез 24.12 и отдельные граничные случаи.
        $cases = [
            [1, null, 'active', 1], [8, null, 'active', 8],
            [1, null, 'active', 1], [1, null, 'active', 1],
            [1, null, null, 0], [1, 0, null, 0],
            [1, null, 'disabled', 0], [1, 100, null, 1],
        ];
        foreach ($cases as $index => [$count, $basePrice, $variantStatus, $total]) {
            $brand = (new Brand())->setTitle("Price $index")->setSlug("price-check-$index");
            $em->persist($brand);
            $em->persist((new BrandModeration())->setBrand($brand)->setStatus('reviewed'));
            for ($i = 0; $i < $count; ++$i) {
                $product = (new Product())->setTitle("Item $i")->setSlug("item-$i")->setBrand($brand)
                    ->setPrice($basePrice);
                $em->persist($product);
                if ($variantStatus !== null) {
                    foreach (['100', '200'] as $price) {
                        $em->persist((new ProductVariant())->setProduct($product)->setPrice($price)
                            ->setStatus($variantStatus)->setStockQty(0));
                    }
                }
            }
            $em->flush();
            $expected[$brand->getId()] = $total;
        }
        $counts = self::getContainer()->get(ProductRepository::class)->pricedCounts(array_keys($expected));
        self::assertEquals(array_filter($expected), $counts);
        foreach ($expected as $id => $count) {
            $client->request('GET', '/api/v1/moderation/queue?id='.$id, [], [], ['HTTP_X_AGENT_TOKEN' => self::TOKEN]);
            self::assertResponseIsSuccessful();
            $data = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($count > 0, $data['items'][0]['has_priced_product']);
        }
    }

    public function testQueueWithoutTokenReturns401(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/moderation/queue');

        $this->assertResponseStatusCodeSame(401);
    }

    public function testQueueWithValidTokenReturnsItems(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/moderation/queue', [], [], ['HTTP_X_AGENT_TOKEN' => 'test-agent-token']);

        $this->assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('items', $data);
    }

    public function testQueueWithoutIdExcludesReviewedModeration(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $brand = (new Brand())->setTitle('Проверенный бренд')->setSlug('reviewed-brand');
        $brand->setStatus(Statuses::Active);
        $em->persist($brand);

        $moderation = (new BrandModeration())->setBrand($brand)->setStatus(BrandModeration::STATUS_REVIEWED);
        $em->persist($moderation);
        $em->flush();

        $client->request('GET', '/api/v1/moderation/queue', [], [], ['HTTP_X_AGENT_TOKEN' => self::TOKEN]);

        $this->assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        $brandIds = array_column($data['items'], 'brand_id');
        $this->assertNotContains($brand->getId(), $brandIds);
    }

    public function testQueueWithExplicitIdReturnsRegardlessOfStatus(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $brand = (new Brand())->setTitle('Проверенный бренд 2')->setSlug('reviewed-brand-2');
        $brand->setStatus(Statuses::Active);
        $em->persist($brand);

        $moderation = (new BrandModeration())->setBrand($brand)->setStatus(BrandModeration::STATUS_REVIEWED);
        $em->persist($moderation);
        $em->flush();

        $client->request(
            'GET',
            '/api/v1/moderation/queue?id=' . $brand->getId(),
            [],
            [],
            ['HTTP_X_AGENT_TOKEN' => self::TOKEN],
        );

        $this->assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertCount(1, $data['items']);
        $this->assertSame($brand->getId(), $data['items'][0]['brand_id']);
    }

    public function testQueueWithUnknownIdReturnsEmptyNot500(): void
    {
        $client = static::createClient();
        $client->request(
            'GET',
            '/api/v1/moderation/queue?id=999999',
            [],
            [],
            ['HTTP_X_AGENT_TOKEN' => self::TOKEN],
        );

        $this->assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame([], $data['items']);
    }

    public function testSlugConflictRequiresTheOriginalRegistrationAndStopsAutomaticProcessing(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $brand = (new Brand())->setTitle('Atelier')->setSlug('atelier-current')->setStatus(Statuses::New);
        $other = (new Brand())->setTitle('Other')->setSlug('atelier-old')->setStatus(Statuses::New);
        $review = (new BrandModeration())->setBrand($brand)->setSource(BrandModeration::SOURCE_SELF_REGISTER);
        $em->persist($brand);
        $em->persist($other);
        $em->persist($review);
        $em->flush();

        $payload = static fn (Brand $target) => json_encode([
            'slug' => $target->getSlug(),
            'moderation_id' => $review->getId(),
            'state_hash' => $review->getStateHash(),
            'red_flags' => ['mirror_slug_conflict'],
        ], JSON_THROW_ON_ERROR);
        $this->postVerdict($client, $payload($other));
        self::assertResponseStatusCodeSame(409);
        self::assertNull($em->getRepository(BrandModeration::class)->findOneByBrand($other));

        $this->postVerdict($client, $payload($brand));
        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $saved = $em->find(BrandModeration::class, $review->getId());
        self::assertSame(BrandModeration::STATUS_REVIEWED, $saved->getStatus());
        self::assertNull($saved->getVerdict());
        self::assertNull($saved->getDecidedAt());
        self::assertSame(['mirror_slug_conflict'], $saved->getCatalogFlags());
        self::assertFalse($saved->getBrand()->isPublishPending());
        $this->postVerdict($client, $payload($brand));
        self::assertResponseStatusCodeSame(409);
    }

    public function testVerdictMinimalPayloadReturns200AndPersistsModeration(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $brand = (new Brand())->setTitle('Русский бренд Ах')->setSlug('russkii-brend-akh');
        $brand->setStatus(Statuses::Active);
        $em->persist($brand);
        $em->flush();

        $body = json_encode([
            'slug'            => 'russkii-brend-akh',
            'verdict'         => 'request_changes',
            'identity_match'  => 'confirmed',
            'control_proof'   => 'unconfirmed',
        ], JSON_THROW_ON_ERROR);

        $this->postVerdict($client, $body);

        $this->assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame('reviewed', $data['status']);
        $this->assertSame($brand->getId(), $data['brand_id']);
        $this->assertSame(1, $data['analyze_attempts']);

        $moderation = $em->getRepository(BrandModeration::class)->findOneBy(['brand' => $brand]);
        $this->assertNotNull($moderation);
        $this->assertSame(BrandModeration::STATUS_REVIEWED, $moderation->getStatus());
        $this->assertSame('request_changes', $moderation->getVerdict());
        $this->assertSame('confirmed', $moderation->getIdentityMatch());
        $this->assertSame('unconfirmed', $moderation->getControlProof());
        $this->assertSame(BrandModeration::SOURCE_MANUAL, $moderation->getSource());
    }

    public function testOldAgentCannotConfirmControlWithoutVerifiedOwner(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $brand = (new Brand())->setTitle('Без подтверждения')->setSlug('no-verified-owner')->setStatus(Statuses::New);
        $em->persist($brand);
        $em->flush();

        $this->postVerdict($client, json_encode([
            'slug' => 'no-verified-owner', 'control_proof' => 'confirmed', 'summary' => 'control=confirmed',
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $moderation = $em->getRepository(BrandModeration::class)->findOneBy(['brand' => $brand]);
        self::assertSame('unconfirmed', $moderation->getControlProof());
        self::assertSame('control=unconfirmed', $moderation->getSummary());
        self::assertSame(Statuses::New, $brand->getStatus());
    }

    public function testVerdictWithLinksCreatesBrandLinkAndSkipsDuplicates(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $brand = (new Brand())->setTitle('Бренд со ссылками')->setSlug('brand-with-links');
        $brand->setStatus(Statuses::Active);
        $em->persist($brand);

        $existing = (new BrandLink())->setBrand($brand)->setLinkUrl('https://vk.com/existing')->setLinkType('vk');
        $existing->setTitle('vk');
        $existing->setSlug('existing-owner-link');
        $existing->setStatus(Statuses::Active);
        $em->persist($existing);
        $em->flush();
        // KernelBrowser не ребутает kernel на первом запросе клиента → без clear() контроллер
        // получил бы из identity map тот же PHP-объект $brand с непрогруженной инверс-стороной
        // links (мы не звали $brand->addLink()) — тест-артефакт, не воспроизводимый в проде
        // (там каждый HTTP-запрос всегда хидратирует бренд заново).
        $em->clear();

        $body = json_encode([
            'slug'    => 'brand-with-links',
            'verdict' => 'approve',
            'links'   => [
                ['link_type' => 'instagram', 'link_url' => 'https://instagram.com/newbrand'],
                ['link_type' => 'vk', 'link_url' => 'https://vk.com/existing'], // дубль — не создаём
            ],
        ], JSON_THROW_ON_ERROR);

        $this->postVerdict($client, $body);
        $this->assertResponseIsSuccessful();

        $em->clear();
        $refreshed = $em->getRepository(Brand::class)->findOneBy(['slug' => 'brand-with-links']);
        $urls = array_map(static fn (BrandLink $l) => $l->getLinkUrl(), $refreshed->getLinks()->toArray());
        sort($urls);
        $this->assertSame(['https://instagram.com/newbrand', 'https://vk.com/existing'], $urls);

        // Повторный вызов не дублирует уже существующую (в т.ч. новую) ссылку.
        $client->request(
            'POST',
            '/api/v1/moderation/verdict',
            [],
            [],
            $this->signedHeaders($body),
            $body,
        );
        $this->assertResponseIsSuccessful();
        $em->clear();
        $refreshed = $em->getRepository(Brand::class)->findOneBy(['slug' => 'brand-with-links']);
        $this->assertCount(2, $refreshed->getLinks());
    }

    public function testVerdictWithNicheAndOriginStatusUpdatesBrand(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $brand = (new Brand())->setTitle('Нишевый бренд')->setSlug('niche-brand');
        $brand->setStatus(Statuses::Active);
        $em->persist($brand);
        $em->flush();

        $body = json_encode([
            'slug'          => 'niche-brand',
            'verdict'       => 'approve',
            'niche_status'  => 'in',
            'origin_status' => 'ru',
        ], JSON_THROW_ON_ERROR);

        $this->postVerdict($client, $body);
        $this->assertResponseIsSuccessful();

        $em->clear();
        $refreshed = $em->getRepository(Brand::class)->findOneBy(['slug' => 'niche-brand']);
        $this->assertSame('in', $refreshed->getNicheStatus());
        $this->assertSame('ru', $refreshed->getOriginStatus());
    }

    public function testVerdictUnknownSlugReturnsNotFound(): void
    {
        $client = static::createClient();
        $body = json_encode(['slug' => 'no-such-brand-slug', 'verdict' => 'approve'], JSON_THROW_ON_ERROR);

        $this->postVerdict($client, $body);

        $this->assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame('not_found', $data['status']);
    }

    public function testVerdictMissingSlugReturns422(): void
    {
        $client = static::createClient();
        $body = json_encode(['verdict' => 'approve'], JSON_THROW_ON_ERROR);

        $this->postVerdict($client, $body);

        $this->assertResponseStatusCodeSame(422);
    }

    public function testVerdictInvalidJsonReturns400(): void
    {
        $client = static::createClient();
        $body = '{not-json';

        $this->postVerdict($client, $body);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testVerdictWithBadSignatureReturns401(): void
    {
        $client = static::createClient();
        $body = json_encode(['slug' => 'russkii-brend-akh', 'verdict' => 'approve'], JSON_THROW_ON_ERROR);

        $client->request(
            'POST',
            '/api/v1/moderation/verdict',
            [],
            [],
            [
                'HTTP_X_AGENT_TOKEN' => self::TOKEN,
                'HTTP_X_SIGNATURE'   => 'deadbeef',
                'CONTENT_TYPE'       => 'application/json',
            ],
            $body,
        );

        $this->assertResponseStatusCodeSame(401);
    }

    private function postVerdict(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client, string $body): void
    {
        $client->request(
            'POST',
            '/api/v1/moderation/verdict',
            [],
            [],
            $this->signedHeaders($body),
            $body,
        );
    }

    /** @return array<string,string> */
    private function signedHeaders(string $body): array
    {
        return [
            'HTTP_X_AGENT_TOKEN' => self::TOKEN,
            'HTTP_X_SIGNATURE'   => hash_hmac('sha256', $body, self::SECRET),
            'CONTENT_TYPE'       => 'application/json',
        ];
    }
}
