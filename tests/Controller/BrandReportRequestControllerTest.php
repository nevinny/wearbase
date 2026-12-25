<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Brand;
use App\Entity\BrandUser;
use App\Service\BrandReportInbox;
use App\Service\BrandMarketing;
use Doctrine\DBAL\Connection;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class BrandReportRequestControllerTest extends DatabaseDependentWebTestCase
{
    private KernelBrowser $client;
    private const PATH = '/ru/for-brands/report/';
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipIfNoDatabase();
        // Кэш лимитера переживает перезапуски PHPUnit. Тестируем реальный лимит с отдельного IP.
        $this->client = static::createClient([], ['REMOTE_ADDR' => '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2))]);
        static::getContainer()->get('limiter.brand_report')->create('email-' . hash('sha256', 'owner@example.com'))->reset();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->ids) as $id) {
            $this->db()->delete('brand_report_request', ['brand_id' => $id]);
            $this->db()->delete('brand_user', ['brand_id' => $id]);
            $this->db()->delete('brand', ['id' => $id]);
        }
        parent::tearDown();
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }

    private function brand(string $slug): Brand
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $brand = (new Brand())->setSlug($slug)->setTitle($slug)->setStatus(Statuses::Active);
        $em->persist($brand);
        $em->flush();
        $this->ids[] = $brand->getId();

        return $brand;
    }

    private function form(string $slug): array
    {
        $page = $this->client->request('GET', self::PATH . $slug);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSelectorNotExists('input[name="placement"][checked]');
        self::assertSelectorNotExists('input[name="consent"][checked]');
        self::assertStringNotContainsString('mc.yandex.ru', $this->client->getResponse()->getContent());

        return $page->selectButton('Запросить бесплатный отчёт')->form([
            'email' => 'Owner@Example.com', 'consent' => true,
        ])->getPhpValues();
    }

    public function testRequestIsPrivateAndDeduplicatedPerBrandWithoutLosingPlacementInterest(): void
    {
        $a = $this->brand('report-first')->getId();
        $this->brand('report-second');
        $path = self::PATH . 'report-first';
        $form = $this->form('report-first');
        $this->client->request('POST', $path, $form);
        self::assertResponseRedirects($path, 303);
        $this->assertEmailCount(1);
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Проверьте почту');
        self::assertStringNotContainsString('owner@example.com', strtolower($this->client->getResponse()->getContent()));
        $row = $this->db()->fetchAssociative('SELECT * FROM brand_report_request WHERE brand_id = ?', [$a]);
        self::assertSame('owner@example.com', $row['email']);
        self::assertSame(0, (int) $row['placement_requested']);
        self::assertSame(substr($row['created_at'], 0, 10), $row['request_day']);

        $form['email'] = ' owner@example.com ';
        foreach (['1', '0'] as $placement) {
            $this->client->request('POST', $path, ['placement' => $placement] + $form);
            self::assertResponseRedirects($path, 303);
            $this->assertEmailCount(0);
        }
        self::assertSame([1], array_map('intval', $this->db()->fetchFirstColumn('SELECT placement_requested FROM brand_report_request WHERE brand_id = ?', [$a])));
        $second = $this->form('report-second');
        $this->client->request('POST', self::PATH . 'report-second', $form);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::PATH . 'report-second', $second);
        self::assertResponseRedirects(self::PATH . 'report-second', 303);
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT COUNT(*) FROM brand_report_request WHERE email = 'owner@example.com'"));
    }

    private function requestConfirmation(string $slug, bool $marketing, bool $recurring = false): string
    {
        $path = self::PATH . $slug;
        $this->client->request('POST', $path, ['marketing' => $marketing ? '1' : '0', 'recurring' => $recurring ? '1' : '0'] + $this->form($slug));
        self::assertResponseRedirects($path, 303);
        $this->assertEmailCount(1);
        $mail = $this->getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        $this->assertEmailAddressContains($mail, 'To', 'owner@example.com');
        self::assertSame(1, preg_match('~href="https://wearbase\.ru(' . $path . '/confirm/[a-f0-9]{64})"~', $mail->getHtmlBody(), $matches));
        $confirmationPath = $matches[1];

        return $confirmationPath;
    }

    private function report(int $id): array
    {
        return $this->db()->fetchAssociative('SELECT * FROM brand_report_request WHERE brand_id = ?', [$id]);
    }

    #[DataProvider('marketingChoices')]
    public function testConfirmationVerifiesEmailAndHonorsBothMarketingChoices(
        bool $requested,
        string $confirmed,
        bool $subscribed,
    ): void {
        $id = $this->brand('report-confirm')->getId();
        $path = $this->requestConfirmation('report-confirm', $requested);
        $row = $this->report($id);
        self::assertSame(hash('sha256', basename($path)), $row['confirmation_hash']);
        self::assertNull($row['email_verified_at']);
        self::assertNull($row['marketing_consent']);

        $confirmation = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSame($row, $this->report($id));
        self::assertCount($requested ? 1 : 0, $confirmation->filter('button[name="marketing"][value="1"]'));
        $token = $confirmation->filter('form input[name="_token"]')->attr('value');

        $this->client->request('POST', $path, ['_token' => 'invalid', 'marketing' => $confirmed]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($row, $this->report($id));

        $this->client->request('POST', $path, ['_token' => $token, 'marketing' => $confirmed]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/brand-claim/' . $id . '"]');
        $verified = $this->report($id);
        self::assertNotNull($verified['email_verified_at']);
        self::assertNull($verified['recurring_confirmed_at']);
        self::assertNull($verified['recurring_token']);
        if ($subscribed) {
            self::assertSame(\App\Service\BrandReportInbox::CONSENT, $verified['marketing_consent']);
            self::assertSelectorExists('a[href="' . self::PATH . 'unsubscribe/' . $verified['unsubscribe_token'] . '"]');
        } else {
            self::assertNull($verified['marketing_consent']);
            self::assertNull($verified['unsubscribe_token']);
        }
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM brand_claim WHERE brand_id = ?', [$id]));

        $this->client->request('POST', $path, ['_token' => $token, 'marketing' => '1']);
        self::assertResponseStatusCodeSame(410);
        self::assertSame($verified, $this->report($id));
    }

    public static function marketingChoices(): iterable
    {
        yield 'явное согласие в обоих шагах' => [true, '1', true];
        yield 'подтверждена только почта' => [true, '0', false];
        yield 'согласие в первом шаге отсутствует' => [false, '1', false];
    }

    public function testResendReplacesOldLinkAndCannotSwitchBrands(): void
    {
        $id = $this->brand('report-resend')->getId();
        $this->brand('report-other');
        $old = $this->requestConfirmation('report-resend', true);
        $this->client->request('GET', str_replace('report-resend', 'report-other', $old));
        self::assertResponseStatusCodeSame(410);
        $this->db()->update('brand_report_request', ['confirmation_sent_at' => '2000-01-01 00:00:00'], ['brand_id' => $id]);
        $new = $this->requestConfirmation('report-resend', false);
        $this->client->request('GET', $old);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', $new);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertStringNotContainsString('mc.yandex.ru', $this->client->getResponse()->getContent());
        self::assertSelectorNotExists('button[name="marketing"][value="1"]');
    }

    public function testExpiredLinkCannotVerifyEmail(): void
    {
        $id = $this->brand('report-expired')->getId();
        $path = $this->requestConfirmation('report-expired', false);
        $confirmation = $this->client->request('GET', $path);
        $token = $confirmation->filter('form input[name="_token"]')->attr('value');

        $this->db()->update('brand_report_request', ['confirmation_expires_at' => '2000-01-01 00:00:00'], ['brand_id' => $id]);
        $this->client->request('POST', $path, ['_token' => $token, 'marketing' => '0']);
        self::assertResponseStatusCodeSame(410);
        self::assertNull($this->report($id)['email_verified_at']);
    }

    public function testIndependentReportAndAdvertisingPermissionsAtDelivery(): void
    {
        $email = 'owner@example.com';
        $brand = $this->brand('purpose-report');
        $owner = UserFactory::withEmail(self::getContainer(), $email);
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $em->persist((new BrandUser())->setBrand($brand)->setUser($owner)->setRole('owner')->setAcceptedAt(new \DateTimeImmutable()));
        $em->flush();
        $path = $this->requestConfirmation('purpose-report', true, true);
        $row = $this->report($brand->getId());
        $send = static fn (string $purpose, string $to = 'owner@example.com') =>
            self::getContainer()->get(BrandReportInbox::class)->sendReport($row['id'], $brand, $to, $purpose, 'Отчёт', '<p>Данные</p>');
        $marketing = static fn () => self::getContainer()->get(BrandMarketing::class)->canSendAdvertising($email);
        self::assertFalse($marketing());
        self::assertFalse($send(BrandReportInbox::ONE_OFF));
        self::assertFalse($send(BrandReportInbox::RECURRING));
        $page = $this->client->request('GET', $path);
        self::assertSelectorExists('input[name="recurring"]:not([checked])');
        $this->client->request('POST', $path, ['_token' => $page->filter('form input[name="_token"]')->attr('value'),
            'marketing' => '1', 'recurring' => '1']);
        self::assertResponseIsSuccessful();
        self::assertTrue($marketing());
        self::assertFalse($send('marketing'));
        self::assertFalse($send(BrandReportInbox::RECURRING, 'another@example.com'));
        self::assertTrue($send(BrandReportInbox::RECURRING));
        $verified = $this->report($brand->getId());
        $unsubscribe = self::PATH.'recurring/unsubscribe/'.$verified['recurring_token'];
        self::assertEmailHtmlBodyContains(self::getMailerMessage(), $unsubscribe);
        $page = $this->client->request('GET', $unsubscribe);
        $this->client->request('POST', $unsubscribe, ['_token' => $page->filter('form input[name="_token"]')->attr('value')]);
        self::assertResponseIsSuccessful();
        self::assertFalse($send(BrandReportInbox::RECURRING));
        self::assertTrue($marketing());
        $inbox = self::getContainer()->get(BrandReportInbox::class);
        self::assertTrue($inbox->unsubscribe($verified['unsubscribe_token']));
        self::assertFalse($marketing());
        self::assertFalse($inbox->unsubscribe($verified['unsubscribe_token']));
        self::assertTrue($send(BrandReportInbox::ONE_OFF));
        self::assertFalse($send(BrandReportInbox::ONE_OFF));
        self::assertEmailCount(1);
    }

    public function testUnsubscribeRequiresPostAndAppliesToEveryBrandForTheEmail(): void
    {
        $ids = [];
        foreach (['report-unsubscribe-one', 'report-unsubscribe-two'] as $slug) {
            $ids[] = $this->brand($slug)->getId();
            $path = $this->requestConfirmation($slug, true);
            $confirmation = $this->client->request('GET', $path);
            $this->client->request('POST', $path, [
                '_token' => $confirmation->filter('form input[name="_token"]')->attr('value'),
                'marketing' => '1',
            ]);
            self::assertResponseIsSuccessful();
        }

        $path = self::PATH . 'unsubscribe/' . $this->report($ids[0])['unsubscribe_token'];
        $page = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        foreach ($ids as $id) {
            self::assertNull($this->report($id)['unsubscribed_at']);
        }
        $this->client->request('POST', $path, ['_token' => $page->filter('form input[name="_token"]')->attr('value')]);
        self::assertResponseIsSuccessful();
        foreach ($ids as $id) {
            self::assertNotNull($this->report($id)['unsubscribed_at']);
        }
    }

    public function testInvalidDataHoneypotAndFloodNeverPersist(): void
    {
        $id = $this->brand('report-bad')->getId();
        $path = self::PATH . 'report-bad';
        $form = $this->form('report-bad');
        foreach ([['email' => 'broken'], ['email' => str_repeat('a', 255) . '@example.org'], ['consent' => '0'], ['consent' => 'yes']] as $bad) {
            $this->client->request('POST', $path, $bad + $form);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('[role="alert"]');
        }
        for ($i = 0; $i < 6; ++$i) {
            $this->client->request('POST', $path, ['company_site' => 'spam'] + $form);
            self::assertResponseRedirects($path, 303);
        }
        $this->client->request('POST', $path, $form);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM brand_report_request WHERE brand_id = ?', [$id]));
    }

    public function testUnavailableBrandsCannotBeRequested(): void
    {
        $this->brand('report-disabled')->setStatus(Statuses::Disabled);
        $this->brand('report-closed')->close();
        $this->brand('report-foreign')->markOrigin('foreign', null, null);
        $this->brand('report-unknown')->markOrigin('unknown', null, null);
        $this->brand('report-merged')->setMergedInto($this->brand('report-main'));
        static::getContainer()->get('doctrine.orm.entity_manager')->flush();
        foreach (['disabled', 'closed', 'foreign', 'unknown', 'merged', 'missing'] as $suffix) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, self::PATH . 'report-' . $suffix);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }
}
