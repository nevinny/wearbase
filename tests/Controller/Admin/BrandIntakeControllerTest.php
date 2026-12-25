<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\LandingLead;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Entity\User as Admin;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BrandIntakeControllerTest extends WebTestCase
{
    private const PATH = '/admin/brand-intake';

    public function testGuestCannotReadOrUpdate(): void
    {
        $client = static::createClient();
        foreach (['GET' => '', 'POST' => '/lead/1'] as $method => $suffix) {
            $client->request($method, self::PATH . $suffix);
            self::assertResponseRedirects();
        }
    }

    public function testRegistrationFollowsItsLeadAndSavingDoesNotModerateOrSend(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin = (new Admin())->setEmail('intake-admin@example.com')->setPassword('unused')->setRoles(['ROLE_ADMIN']);
        $owner = (new User())->setEmail('intake-owner@example.com')->setPassword('unused');
        $brand = (new Brand())->setTitle('Intake Brand')->setSlug('intake-brand')->setStatus(Statuses::New);
        $member = (new BrandUser())->setBrand($brand)->setUser($owner)->setRole('owner')->setAcceptedAt(new \DateTimeImmutable());
        $moderation = (new BrandModeration())->setBrand($brand)->setStatus('reviewed')->setVerdict('request_changes');
        $lead = (new LandingLead())->setBrandName('INTAKE BRAND')->setEmail('Intake-owner@example.com');
        $other = (new LandingLead())->setBrandName('Intake Brand')->setEmail('intake-other@example.com')->setWebsite('javascript:alert(1)');
        foreach ([$admin, $owner, $brand, $member, $moderation, $lead, $other] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->getConnection()->insert('brand_marketing_consent', [
            'email' => $other->getEmail(), 'source' => 'for-brands', 'consent_text' => 'Тест',
            'requested_at' => '2026-12-22 19:00:00', 'confirmed_at' => '2026-12-22 19:01:00',
        ]);
        $client->loginUser($admin, 'admin');
        $path = self::PATH . '/registration/' . $moderation->getId();
        $key = '#registration-' . $moderation->getId();
        $page = $client->request('GET', self::PATH);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains($key, 'Заявка №' . $lead->getId());
        self::assertSelectorTextContains($key, 'Почта не подтверждена');
        self::assertSelectorNotExists('#lead-' . $lead->getId());
        self::assertSelectorTextContains('#lead-' . $other->getId(), 'Подписка на письма подтверждена');
        self::assertSelectorTextContains($key, 'Нет активного согласия');
        self::assertSelectorNotExists('a[href^="javascript:alert"]');

        $token = $page->filter($key . ' input[name="_token"]')->attr('value');
        $client->request('POST', $path, ['stage' => 'replied']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $path, ['_token' => $token, 'stage' => 'approved']);
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', $path, ['_token' => $token, 'stage' => 'replied', 'note' => 'Выслали инструкцию']);
        self::assertResponseRedirects(null, 303);
        self::assertEmailCount(0);
        $client->request('GET', self::PATH . '?stage=replied');
        self::assertSelectorTextContains($key, 'Выслали инструкцию');
        self::assertSelectorTextContains($key, 'Ждёт решения');
        self::assertSelectorNotExists('#lead-' . $other->getId());

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $live = $em->find(Brand::class, $brand->getId())->setStatus(Statuses::Active)->setPublishedAt(new \DateTime());
        $duplicate = (new Brand())->setTitle('Intake duplicate')->setSlug('intake-duplicate')->setStatus(Statuses::Deleted)->setMergedInto($live);
        $archive = (new BrandModeration())->setBrand($duplicate)->setStatus('archived');
        $em->persist($duplicate);
        $em->persist($archive);
        $em->flush();
        $em->getConnection()->update('brand_moderation', ['intake_stage' => 'closed'], ['id' => $moderation->getId()]);
        $client->request('GET', self::PATH . '?stage=closed&focus=incomplete');
        self::assertSelectorTextContains($key, 'Опубликовано');
        self::assertSelectorTextContains($key, 'Выслали инструкцию');
        self::assertSelectorTextContains($key, 'пустой карточки');
        self::assertSelectorExists($key . ' a[href$="/intake-brand"]');
        foreach (['mail', 'manual', 'incomplete', 'photos'] as $focus) {
            self::assertSelectorTextContains('[data-focus="'.$focus.'"]', '· 1');
        }
        self::assertSelectorTextContains('[data-focus="reels"]', '· 0');
        foreach (['duplicates', 'archived'] as $focus) {
            $client->request('GET', self::PATH . '?focus=' . $focus);
            self::assertSelectorTextContains('#registration-' . $archive->getId(), 'В архиве');
            self::assertSelectorNotExists($key);
        }
        $db = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        foreach ([$archive, $moderation] as $fixture) {
            $db->delete('brand_moderation', ['id' => $fixture->getId()]);
        }
    }
}
