<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ModerateTickCommand;
use App\Entity\Brand;
use App\Entity\BrandSourceUrl;
use App\Notification\AdminNotifier;
use App\Service\BrandActionSigner;
use App\Service\BrandSourceFinder;
use App\Service\BraveSearchClient;
use App\Service\Moderation\ApplicationMatcher;
use App\Service\NearDuplicateDetector;
use App\Service\SearxClient;
use App\Service\SearxUnavailableException;
use App\Service\UrlFilter;
use App\Service\WebScraperService;
use App\Service\YandexSearchClient;
use App\Service\YandexSearchMeter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Юнит-тесты на два дефекта первого живого прогона `app:brand:moderate-tick --id=3673`
 * (реальный самрег-бренд «Русский бренд АХ!», ahsilk.ru):
 *
 *  Bug 1 — decideVerdict() отклонял ("reject") настоящий бренд из-за identity_match=no_trace/
 *          unconfirmed, хотя по docs/brand_self_service.md §3 автоотказ допустим ТОЛЬКО
 *          при niche_status=off либо origin_status foreign/unknown.
 *  Bug 2 — сайт не находился, потому что discoverTiered() угадывает домен из слага/названия
 *          (провал для патологических названий), хотя элементарно находится по контактам
 *          заявки (телефон/email).
 *
 * Сеть не дёргаем: YandexSearchClient и WebScraperService — моки. ApplicationMatcher — настоящий
 * (детерминированный, без сети — как и в ApplicationMatcherTest), чтобы discoverByContacts()
 * реально прогонял ту же логику подтверждения, что и боевой путь.
 */
class ModerateTickCommandTest extends TestCase
{
    private function makeCommand(
        ?YandexSearchClient $yandex = null,
        ?WebScraperService $scraper = null,
        ?SearxClient $searx = null,
        ?BraveSearchClient $brave = null,
        ?BrandSourceFinder $sourceFinder = null,
        ?EntityManagerInterface $em = null,
        ?HttpClientInterface $httpClient = null,
        ?AdminNotifier $notifier = null,
        ?YandexSearchMeter $yandexMeter = null,
        ?string $projectDir = null,
    ): ModerateTickCommand {
        return new ModerateTickCommand(
            $httpClient ?? $this->createMock(HttpClientInterface::class),
            $sourceFinder ?? $this->createMock(BrandSourceFinder::class),
            $scraper ?? $this->createMock(WebScraperService::class),
            new ApplicationMatcher(),
            $this->createMock(NearDuplicateDetector::class),
            $yandexMeter ?? $this->createMock(YandexSearchMeter::class),
            $yandex ?? $this->createMock(YandexSearchClient::class),
            // По умолчанию неконфигурированы (пустой URL/ключ) — isConfigured() false,
            // searchAnyEngine молча их пропускает, сеть не дёргается.
            $searx ?? new SearxClient($this->createMock(HttpClientInterface::class), ''),
            $brave ?? new BraveSearchClient($this->createMock(HttpClientInterface::class), ''),
            $notifier ?? $this->createMock(AdminNotifier::class),
            $this->createMock(BrandActionSigner::class),
            $em ?? $this->createMock(EntityManagerInterface::class),
            'https://example.test',
            'token',
            'secret',
            $projectDir ?? sys_get_temp_dir(),
            new \App\Service\Moderation\SelfRegistrationMirror($em ?? $this->createMock(EntityManagerInterface::class)),
        );
    }

    private function invoke(ModerateTickCommand $command, string $method, array $args): mixed
    {
        return (new \ReflectionMethod($command, $method))->invoke($command, ...$args);
    }

    // ── Bug 1: маппинг вердикта — docs/brand_self_service.md §3 ─────────────────

    #[DataProvider('verdictMatrix')]
    public function testVerdictMapping(string $identity, ?string $niche, ?string $origin, array $redFlags, string $expected): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => $identity, 'control_proof' => 'unconfirmed', 'evidence' => []];

        $this->assertSame($expected, $this->invoke($command, 'decideVerdict', [$match, $redFlags, $niche, $origin]));
    }

    public static function verdictMatrix(): iterable
    {
        // Кейс «АХ!»: сайт не найден (no_trace), ниша/происхождение не зеркалированы на Mac
        // (null — обычное дело для self-reg брендов, см. classifyOnMacIfMirrored) — это НЕ
        // должно быть автоотказом настоящему бренду.
        yield 'no_trace + null niche/origin -> request_changes'      => ['no_trace', null, null, [], 'request_changes'];
        yield 'unconfirmed + null niche/origin -> request_changes'   => ['unconfirmed', null, null, [], 'request_changes'];
        yield 'weak + null niche/origin -> request_changes'          => ['weak', null, null, [], 'request_changes'];
        yield 'confirmed + no niche/origin -> review'                 => ['confirmed', null, null, [], 'request_changes'];
        yield 'confirmed + red flags -> request_changes (человек)'   => ['confirmed', null, null, ['no_links'], 'request_changes'];
        yield 'confirmed + niche off -> reject (гейт важнее identity)' => ['confirmed', 'off', null, [], 'reject'];
        yield 'no_trace + niche off -> reject (гейт важнее no_trace)'  => ['no_trace', 'off', null, [], 'reject'];
        yield 'no_trace + origin foreign -> reject'                   => ['no_trace', null, 'foreign', [], 'reject'];
        yield 'no_trace + origin unknown -> reject'                   => ['no_trace', null, 'unknown', [], 'reject'];
        yield 'confirmed + niche in + origin ru -> publish'           => ['confirmed', 'in', 'ru', [], 'publish'];
    }

    /**
     * Инвариант из задачи: `no_trace` никогда не даёт `reject`, пока ниша/происхождение
     * (единственный легитимный источник автоотказа) этого не требуют.
     */
    public function testNoTraceNeverRejectsWithoutNicheOrOriginGate(): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => 'no_trace', 'control_proof' => 'unconfirmed', 'evidence' => []];

        foreach ([null, 'in'] as $niche) {
            foreach ([null, 'ru'] as $origin) {
                $verdict = $this->invoke($command, 'decideVerdict', [$match, [], $niche, $origin]);
                $this->assertNotSame('reject', $verdict, "niche={$niche} origin={$origin} не должны давать reject при no_trace");
            }
        }
    }

    public function testBuildSummaryExplainsNoTraceReason(): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => 'no_trace', 'control_proof' => 'unconfirmed', 'evidence' => []];

        $summary = $this->invoke($command, 'buildSummary', [$match, [], [], 'ниша/происхождение: бренд не зеркалирован на Mac — не определены (этап 2)']);

        $this->assertStringContainsString('нужна ссылка на сайт/соцсеть', $summary);
    }

    // ── Bug 2: поиск кандидатов по контактам заявки (телефон в 3 форматах + email) ──

    public function testDiscoverByContactsSearchesPhoneInThreeFormatsAndEmail(): void
    {
        $seenQueries = [];
        $yandex = $this->createMock(YandexSearchClient::class);
        $yandex->method('isConfigured')->willReturn(true);
        $yandex->method('search')->willReturnCallback(function (string $q) use (&$seenQueries): array {
            $seenQueries[] = $q;

            return []; // ни на одном запросе ничего не находим — должны дойти до конца списка
        });

        $command = $this->makeCommand($yandex);
        $item    = ['phone' => '+7 968 614 6174', 'email' => 'ah.silk@yandex.ru'];

        $result = $this->invoke($command, 'discoverByContacts', [$item]);

        $this->assertNull($result);
        $this->assertSame(
            ['+79686146174', '89686146174', '9686146174', 'ah.silk@yandex.ru'],
            $seenQueries,
        );
    }

    public function testDiscoverByContactsConfirmsCandidateAndStopsEarly(): void
    {
        $html = <<<'HTML'
            <html><head><title>AH Silk</title></head>
            <body><p>Тел: <a href="tel:+79686146174">+7 968 614-61-74</a></p></body></html>
            HTML;

        $calls  = 0;
        $yandex = $this->createMock(YandexSearchClient::class);
        $yandex->method('isConfigured')->willReturn(true);
        $yandex->method('search')->willReturnCallback(function () use (&$calls): array {
            $calls++;

            return [['url' => 'https://ahsilk.ru/', 'title' => 'AH Silk', 'content' => '']];
        });

        $scraper = $this->createMock(WebScraperService::class);
        $scraper->method('fetch')->willReturn(['url' => 'https://ahsilk.ru/', 'httpStatus' => 200, 'html' => $html]);

        $command = $this->makeCommand($yandex, $scraper);
        $item    = ['phone' => '+7 968 614 6174', 'email' => 'ah.silk@yandex.ru'];

        $result = $this->invoke($command, 'discoverByContacts', [$item]);

        $this->assertNotNull($result);
        $this->assertSame('https://ahsilk.ru/', $result->url);
        $this->assertTrue($result->live);
        $this->assertSame(1, $calls, 'первый же запрос (+7…) уже нашёл и подтвердил кандидата — остальные форматы не нужны');
    }

    public function testDiscoverByContactsReturnsNullWithoutPhoneOrEmail(): void
    {
        $yandex = $this->createMock(YandexSearchClient::class);
        $yandex->expects($this->never())->method('search');

        $command = $this->makeCommand($yandex);

        $this->assertNull($this->invoke($command, 'discoverByContacts', [[]]));
    }

    // ── Дешёвые кандидаты-домены (email + название) ──────────────────────────────

    public function testGuessDomainCandidatesFromEmailInRightOrder(): void
    {
        $command = $this->makeCommand();

        // «Русский бренд АХ!» — генерик-филлер («русский», «бренд») отфильтрован,
        // «ах» короче 3 символов — из названия кандидатов нет, только из email.
        $candidates = $this->invoke($command, 'guessDomainCandidates', ['Русский бренд АХ!', 'ah.silk@yandex.ru']);

        $this->assertSame(
            ['https://ahsilk.ru', 'https://ahsilk.com', 'https://ahsilk.store', 'https://ahsilk.shop'],
            $candidates,
        );
    }

    public function testProbeDomainCandidatesRejectsLiveButUnconfirmedCandidate(): void
    {
        // Ловушка ahsilk.com: домен отвечает 200, но это другая компания — ни телефон,
        // ни email, ни название заявителя на странице не встречаются.
        $html = '<html><head><title>AH Silk Co., Ltd — Chinese silk manufacturer</title></head><body>Contact us</body></html>';
        $scraper = $this->createMock(WebScraperService::class);
        $scraper->method('fetch')->willReturnCallback(
            static fn (string $url): array => ['url' => $url, 'httpStatus' => 200, 'html' => $html],
        );

        $command = $this->makeCommand(null, $scraper);
        $item    = ['email' => 'ah.silk@yandex.ru', 'phone' => '+7 968 614 6174'];

        $result = $this->invoke($command, 'probeDomainCandidates', [$item, 'Русский бренд АХ!']);

        $this->assertNull($result, 'кандидат живой, но не подтверждён матчером — должен быть отброшен');
    }

    public function testProbeDomainCandidatesConfirmsByPhoneAndBecomesLiveOwnSite(): void
    {
        $html = <<<'HTML'
            <html><head><title>AH Silk</title></head>
            <body><p>Тел: <a href="tel:+79686146174">+7 968 614-61-74</a></p></body></html>
            HTML;
        $scraper = $this->createMock(WebScraperService::class);
        $scraper->method('fetch')->willReturnCallback(
            static fn (string $url): array => ['url' => $url, 'httpStatus' => 200, 'html' => $html],
        );

        $command = $this->makeCommand(null, $scraper);
        $item    = ['email' => 'ah.silk@yandex.ru', 'phone' => '+7 968 614 6174'];

        $result = $this->invoke($command, 'probeDomainCandidates', [$item, 'Русский бренд АХ!']);

        $this->assertNotNull($result);
        $this->assertSame('https://ahsilk.ru', $result->url);
        $this->assertSame(BrandSourceUrl::TYPE_OWN_SITE, $result->sourceType);
        $this->assertTrue($result->live);

        // Тот же матчер, что использует processItem() — телефон подтверждён, identity не ниже weak.
        $match = (new ApplicationMatcher())->evaluate(
            ['title' => 'Русский бренд АХ!', 'email' => $item['email'], 'phone' => $item['phone']],
            [['url' => $result->url, 'html' => $html]],
            'ahsilk.ru',
            null,
        );
        $this->assertContains($match['identity_match'], ['weak', 'confirmed']);
    }

    // ── Многодвижковый поиск для discoverByContacts ──────────────────────────────

    public function testSearchAnyEngineSurvivesDeadYandexKeyAndUnconfiguredEngines(): void
    {
        // Живой факт 2026-07-30: ключ Yandex Search API мёртв (401), SearXNG/Brave здесь
        // не сконфигурированы — прогон не должен падать, просто вернуть [].
        $yandex = $this->createMock(YandexSearchClient::class);
        $yandex->method('isConfigured')->willReturn(true);
        $yandex->method('search')->willThrowException(new \RuntimeException('401 Unknown api key'));

        $command = $this->makeCommand($yandex);

        $result = $this->invoke($command, 'searchAnyEngine', ['ah.silk@yandex.ru']);

        $this->assertSame([], $result);
    }

    // ── Замыкание конвейера: подтверждённый сайт → payload вердикта (brand_link) ────

    public function testBuildLinksPayloadIncludesConfirmedSiteAsWebsite(): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => 'confirmed', 'control_proof' => 'unconfirmed', 'evidence' => []];
        $pages   = [['url' => 'https://ahsilk.ru/', 'html' => '<html><body>no links here</body></html>']];

        $links = $this->invoke($command, 'buildLinksPayload', [$match, $pages]);

        $this->assertSame([['link_type' => 'website', 'link_url' => 'https://ahsilk.ru/']], $links);
    }

    #[DataProvider('unconfirmedIdentityMatrix')]
    public function testBuildLinksPayloadSkipsUnconfirmedCandidate(string $identity): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => $identity, 'control_proof' => 'unconfirmed', 'evidence' => []];
        $pages   = [['url' => 'https://ahsilk.ru/', 'html' => '<html><body>Instagram: <a href="https://instagram.com/ahsilk">ig</a></body></html>']];

        $this->assertSame([], $this->invoke($command, 'buildLinksPayload', [$match, $pages]));
    }

    public static function unconfirmedIdentityMatrix(): iterable
    {
        yield 'weak'        => ['weak'];
        yield 'unconfirmed' => ['unconfirmed'];
        yield 'no_trace'    => ['no_trace'];
    }

    public function testBuildLinksPayloadIsIdempotentAcrossRepeatedRuns(): void
    {
        $command = $this->makeCommand(null, $this->realScraper());
        $match   = ['identity_match' => 'confirmed', 'control_proof' => 'unconfirmed', 'evidence' => []];
        $pages   = [['url' => 'https://ahsilk.ru/', 'html' => '<html><body><a href="https://vk.com/ahsilk">vk</a></body></html>']];

        $first  = $this->invoke($command, 'buildLinksPayload', [$match, $pages]);
        $second = $this->invoke($command, 'buildLinksPayload', [$match, $pages]);

        $this->assertSame($first, $second, 'команда детерминирована — повторный прогон по тем же страницам не должен менять payload');
    }

    public function testExtractSocialLinksClassifiesAndExcludesSelfAndJobDomains(): void
    {
        $html = <<<'HTML'
            <html><body>
                <a href="https://instagram.com/ahsilk">ig</a>
                <a href="https://vk.com/ahsilk">vk</a>
                <a href="https://t.me/ahsilk">tg</a>
                <a href="https://www.wildberries.ru/brands/ahsilk">wb</a>
                <a href="https://wearbase.ru/ru/brand/ahsilk">self</a>
                <a href="https://hh.ru/vacancy/123">job</a>
                <a href="https://example.com/about">unrelated external</a>
                <a href="https://instagram.com/ahsilk">ig dup</a>
            </body></html>
            HTML;

        $command = $this->makeCommand(null, $this->realScraper());
        $pages   = [['url' => 'https://ahsilk.ru/', 'html' => $html]];

        $links = $this->invoke($command, 'extractSocialLinks', [$pages]);

        $byType = array_column($links, 'link_url', 'link_type');
        $this->assertSame(
            [
                'instagram'   => 'https://instagram.com/ahsilk',
                'vk'          => 'https://vk.com/ahsilk',
                'telegram'    => 'https://t.me/ahsilk',
                'marketplace' => 'https://www.wildberries.ru/brands/ahsilk',
            ],
            $byType,
            'self-домен (wearbase.ru) и job-хост (hh.ru) режутся UrlFilter внутри extractLinks; example.com не соцсеть/маркетплейс — не кандидат; дубль instagram схлопнут',
        );
    }

    public function testExtractSocialLinksCapsAtSix(): void
    {
        $hosts = ['instagram.com/a', 'vk.com/a', 't.me/a', 'youtube.com/a', 'tiktok.com/a', 'ozon.ru/a', 'facebook.com/a'];
        $html  = '<html><body>' . implode('', array_map(static fn (string $h) => "<a href=\"https://{$h}\">l</a>", $hosts)) . '</body></html>';

        $command = $this->makeCommand(null, $this->realScraper());
        $links   = $this->invoke($command, 'extractSocialLinks', [[['url' => 'https://ahsilk.ru/', 'html' => $html]]]);

        $this->assertCount(6, $links, 'кап MAX_SOCIAL_LINKS=6, седьмой (facebook.com) отброшен');
    }

    // ── checklist(): inn/production_place не собираются на этапе самрега — не missing ───

    public function testIncompleteCardAndMissingLinksRemainActionable(): void
    {
        $command = $this->makeCommand();
        [$missing, $flags] = $this->invoke($command, 'checklist', [['link_count' => 0]]);
        self::assertContains('links', $missing);
        self::assertContains('no_links', $flags);
        $args = [['identity_match' => 'confirmed'], [], 'in', 'ru'];
        self::assertSame('publish', $this->invoke($command, 'decideVerdict', [...$args, ['price']]));
        self::assertSame('publish', $this->invoke($command, 'decideVerdict', [...$args, ['founding_year']]));
    }

    public function testChecklistNoLongerRequiresInnOrProductionPlace(): void
    {
        $command = $this->makeCommand();
        $item = [
            'logo'               => 'logo.png',
            'has_priced_product' => true,
            'founding_year'      => 2020,
            'description'        => 'Бренд одежды ручной работы',
            'has_official_link'  => true,
            'link_count'         => 1,
        ];

        [$missing, ] = $this->invoke($command, 'checklist', [$item]);

        $this->assertSame([], $missing, 'все прочие поля заполнены — missing должен быть пуст, inn/production_place больше не требуются');
    }

    // ── Деградация при недоступном поиске: SearxUnavailableException не роняет анализ ───

    public function testBuildSummaryFlagsSearchDown(): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => 'weak', 'control_proof' => 'unconfirmed', 'evidence' => []];

        $summary = $this->invoke($command, 'buildSummary', [$match, [], [], '', true]);

        $this->assertStringContainsString('поиск недоступен', $summary);
    }

    public function testBuildTgTextFlagsSearchDown(): void
    {
        $command = $this->makeCommand();
        $match   = ['identity_match' => 'weak', 'control_proof' => 'unconfirmed', 'evidence' => []];

        $tgText = $this->invoke($command, 'buildTgText', ['Бренд', $match, [], [], 'summary', true]);

        $this->assertStringContainsString('поиск недоступен', $tgText);
    }

    public function testProcessItemPostsVerdictViaProbeWhenDiscoverTieredThrows(): void
    {
        $html = <<<'HTML'
            <html><head><title>AH Silk</title></head>
            <body><p>Тел: <a href="tel:+79686146174">+7 968 614-61-74</a></p></body></html>
            HTML;

        $sourceFinder = $this->createMock(BrandSourceFinder::class);
        $sourceFinder->method('discoverTiered')->willThrowException(new SearxUnavailableException('SearXNG down'));

        $scraper = $this->createMock(WebScraperService::class);
        $scraper->method('fetch')->willReturnCallback(
            static fn (string $url): array => ['url' => $url, 'httpStatus' => 200, 'html' => $html],
        );
        $scraper->method('discoverSitePages')->willReturn([]);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn(false);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $capturedBody = null;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())->method('request')->willReturnCallback(
            function (string $method, string $url, array $options = []) use (&$capturedBody) {
                $capturedBody = $options['body'] ?? null;

                return $this->createMock(ResponseInterface::class);
            },
        );

        $command = $this->makeCommand(null, $scraper, null, null, $sourceFinder, $em, $httpClient);
        $item = ['title' => 'AH Silk', 'email' => 'info@ahsilk.ru', 'phone' => '+7 968 614 6174', 'brand_id' => 123,
            'owner_email' => 'owner@ahsilk.ru', 'owner_email_verified' => false, 'link_count' => 0];

        $io     = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $result = $this->invoke($command, 'processItem', [$item, $io, false]);

        $this->assertTrue($result, 'вердикт должен постится даже когда discoverTiered упал по недоступности поиска');
        $this->assertNotNull($capturedBody, 'постVerdict должен был улететь на прод');

        $payload = json_decode((string) $capturedBody, true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('поиск недоступен', $payload['summary']);
        self::assertSame('confirmed', $payload['identity_match']);
        self::assertSame('unconfirmed', $payload['control_proof']);
        self::assertSame('request_changes', $payload['verdict']);
        self::assertNotEmpty($payload['links']);
        self::assertNotContains('links', $payload['missing']);
        self::assertNotContains('no_links', $payload['red_flags']);
        self::assertStringNotContainsString('no_links', $payload['summary']);
    }

    public function testSlugConflictGoesToManualReviewWithoutChangingTheOtherBrand(): void
    {
        $other = (new Brand())->setSlug('atelier')->setTitle('Other')->setPublishPending(true);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturnCallback(
            static fn (array $criteria) => $criteria === ['slug' => 'atelier'] ? $other : null,
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $em->expects(self::never())->method('wrapInTransaction');

        $items = [
            ['slug' => 'atelier', 'title' => 'Atelier', 'status' => 'new', 'self_register' => true,
                'brand_id' => 42, 'moderation_id' => 7, 'state_hash' => 'current'],
            ['slug' => 'next', 'title' => 'Next', 'brand_id' => 43],
        ];
        $posts = [];
        $client = new MockHttpClient(static function ($method, $url, $options) use ($items, &$posts) {
            if ($method === 'GET') {
                return new MockResponse(json_encode(['items' => $items], JSON_THROW_ON_ERROR));
            }
            self::assertSame('https://example.test/api/v1/moderation/verdict', $url);
            $posts[] = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);

            return new MockResponse('{"status":"reviewed","telegram_handled":true}');
        });
        $notifier = $this->createMock(AdminNotifier::class);
        $notifier->method('isEnabled')->willReturn(true);
        $notifier->expects(self::never())->method('send');
        $meter = $this->createStub(YandexSearchMeter::class);
        $meter->method('allowed')->willReturn(true);
        $tester = new CommandTester($this->makeCommand(em: $em, httpClient: $client, notifier: $notifier, yandexMeter: $meter));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--max' => 1]));
        self::assertStringContainsString('адрес занят другой карточкой', $tester->getDisplay());
        self::assertSame([], $posts);
        self::assertSame(Command::SUCCESS, $tester->execute(['--max' => 1]));
        self::assertSame(['atelier'], array_column($posts, 'slug'));
        $posts = [];
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(['atelier', 'next'], array_column($posts, 'slug'));
        $review = $posts[0];
        self::assertSame(7, $review['moderation_id']);
        self::assertSame('current', $review['state_hash']);
        self::assertSame(['mirror_slug_conflict'], $review['red_flags']);
        self::assertStringContainsString('ручная сверка', $review['summary']);
        foreach (['verdict', 'identity_match', 'control_proof', 'niche_status', 'origin_status', 'links', 'suggestions', 'evidence'] as $key) {
            self::assertEmpty($review[$key] ?? null, $key);
        }
        self::assertNull($other->getMirrorProdId());
        self::assertSame('Other', $other->getTitle());
        self::assertTrue($other->isPublishPending());
    }

    public function testSlugConflictDoesNotAcknowledgeAStaleReviewOrBypassAClosedMirror(): void
    {
        $item = ['brand_id' => 42, 'title' => 'Atelier', 'slug' => 'atelier', 'self_register' => true,
            'status' => 'new', 'moderation_id' => 7, 'state_hash' => 'expired'];
        $local = (new Brand())->setMirrorProdId(42)->setSlug('old');
        $other = (new Brand())->setSlug('atelier');
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturnCallback(
            static fn (array $criteria) => isset($criteria['mirrorProdId']) ? $local : $other,
        );
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $client = new MockHttpClient(new MockResponse('{"status":"stale"}', ['http_code' => 409]));
        $command = $this->makeCommand(em: $em, httpClient: $client);
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());

        try {
            $this->invoke($command, 'processItem', [$item, $io, false]);
            self::fail('Отказ API должен дойти до обработки ошибок очереди');
        } catch (\Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface $e) {
            self::assertSame(409, $e->getResponse()->getStatusCode());
        }
        $local->close();
        self::assertFalse($this->invoke($command, 'processItem', [$item, $io, false]));
        self::assertSame(1, $client->getRequestsCount());
        self::assertSame('old', $local->getSlug());
    }

    // ── Алертинг простоя: очередь непуста, вердиктов 0 → FAILURE + троттлированный TG ──

    public function testExecuteFailsAndAlertsWhenQueueNonEmptyButZeroVerdictsPosted(): void
    {
        $projectDir = sys_get_temp_dir() . '/moderate_tick_test_' . uniqid('', true);
        mkdir($projectDir . '/var', 0777, true);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('toArray')->willReturn(['items' => [
            ['title' => 'A', 'slug' => 'a', 'analyze_attempts' => 3],
            ['title' => 'B', 'slug' => 'b', 'analyze_attempts' => 3],
        ]]);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())->method('request')->willReturn($response);

        $notifier = $this->createMock(AdminNotifier::class);
        $notifier->method('isEnabled')->willReturn(true);
        $notifier->expects($this->once())->method('send');

        $yandexMeter = $this->createMock(YandexSearchMeter::class);
        $yandexMeter->method('allowed')->willReturn(true);

        $command = $this->makeCommand(
            httpClient: $httpClient,
            notifier: $notifier,
            yandexMeter: $yandexMeter,
            projectDir: $projectDir,
        );

        $tester = new CommandTester($command);
        $exit   = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exit, 'оба элемента очереди упёрлись в лимит попыток — 0 вердиктов должны давать красный exit');
    }

    public function testStalledAlertIsThrottledOncePerDayButStillFails(): void
    {
        $projectDir = sys_get_temp_dir() . '/moderate_tick_test_' . uniqid('', true);
        mkdir($projectDir . '/var', 0777, true);
        $today = (new \DateTime('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
        file_put_contents($projectDir . '/var/moderate_tick_state.json', json_encode(['alerted_on' => $today]));

        $response = $this->createMock(ResponseInterface::class);
        $response->method('toArray')->willReturn(['items' => [
            ['title' => 'A', 'slug' => 'a', 'analyze_attempts' => 3],
        ]]);
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->once())->method('request')->willReturn($response);

        $notifier = $this->createMock(AdminNotifier::class);
        $notifier->method('isEnabled')->willReturn(true);
        $notifier->expects($this->never())->method('send');

        $yandexMeter = $this->createMock(YandexSearchMeter::class);
        $yandexMeter->method('allowed')->willReturn(true);

        $command = $this->makeCommand(
            httpClient: $httpClient,
            notifier: $notifier,
            yandexMeter: $yandexMeter,
            projectDir: $projectDir,
        );

        $tester = new CommandTester($command);
        $exit   = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exit, 'троттлится только TG, exit код остаётся красным «пока не починят»');
    }

    /**
     * Ложный флаг `duplicate_candidate:title~rishi` на самом бренде rishi: собственная строка
     * brand попадала в кандидаты и совпадала с собой на 100%.
     */
    public function testDuplicateFlagsExcludeOwnSlug(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchAllAssociative')->willReturn([
            ['slug' => 'rishi', 'title' => 'Rishi'],
            ['slug' => 'rishi-store', 'title' => 'Rishi Store'],
        ]);
        $conn->method('fetchAssociative')->willReturn(false);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        $dup = $this->createMock(NearDuplicateDetector::class);
        $dup->method('similarity')->willReturn(1.0);

        $command = new ModerateTickCommand(
            $this->createMock(HttpClientInterface::class),
            $this->createMock(BrandSourceFinder::class),
            $this->createMock(WebScraperService::class),
            new ApplicationMatcher(),
            $dup,
            $this->createMock(YandexSearchMeter::class),
            $this->createMock(YandexSearchClient::class),
            new SearxClient($this->createMock(HttpClientInterface::class), ''),
            new BraveSearchClient($this->createMock(HttpClientInterface::class), ''),
            $this->createMock(AdminNotifier::class),
            $this->createMock(BrandActionSigner::class),
            $em,
            'https://example.test',
            'token',
            'secret',
            sys_get_temp_dir(),
            new \App\Service\Moderation\SelfRegistrationMirror($em),
        );

        $this->assertSame(['duplicate_candidate:title~rishi-store'], $this->invoke($command, 'duplicateFlags', ['Rishi', null, 'rishi']));
        $this->assertSame(['duplicate_candidate:title~rishi'], $this->invoke($command, 'duplicateFlags', ['Rishi', null, '']), 'без slug поведение прежнее');
    }

    public function testDomainChecksOnlyLiveMatchesAndIgnoresMergedAliases(): void
    {
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE brand (id INTEGER, title TEXT, slug TEXT, status TEXT, merged_into_id INTEGER)');
        $db->executeStatement('CREATE TABLE brand_link (brand_id INTEGER, link_url TEXT, status TEXT)');
        $db->executeStatement("INSERT INTO brand VALUES (1,'Shop','shop','new',NULL),
            (2,'Shop','alias','deleted',1),(3,'Else','else','active',NULL),(4,'Test','gone','deleted',NULL)");
        $db->executeStatement("INSERT INTO brand_link VALUES (1,'https://shop.test','active'),
            (2,'https://shop.test/','active'),(3,'https://notshop.test/','active'),
            (3,'https://shop.test','deleted'),(4,'https://shop.test','active')");
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $command = $this->makeCommand(em: $em);
        $site = new \App\Service\Discovery\DiscoveredUrl('https://shop.test', BrandSourceUrl::TYPE_OWN_SITE, 1, 1.0, true);
        $args = ['Shop', $site, 'shop'];
        self::assertSame([], $this->invoke($command, 'duplicateFlags', $args));
        $db->executeStatement("INSERT INTO brand_link VALUES (3,'https://www.SHOP.test/about','active')");
        self::assertSame(['duplicate_candidate:domain~else'], $this->invoke($command, 'duplicateFlags', $args));
    }

    public function testRecheckPreservesManualOriginButReclassifiesAutomaticDecisions(): void
    {
        foreach (['manual' => 1, 'llm: previous' => 2] as $reason => $calls) {
            $brand = new \App\Entity\Brand();
            $brand->markOrigin('ru', $reason, new \DateTime());
            $app = $this->createMock(\Symfony\Component\Console\Application::class);
            $commands = [];
            $app->expects(self::exactly($calls))->method('find')->willReturnCallback(function ($name) use (&$commands) {
                $commands[] = $name;
                return $this->createMock(Command::class);
            });
            $command = $this->makeCommand();
            $command->setApplication($app);
            $result = $this->invoke($command, 'classifyOnMacIfMirrored', [$brand, false]);
            self::assertSame('ru', $result[1]);
            self::assertSame('app:brand:niche-check', $commands[0]);
            self::assertSame($reason !== 'manual', in_array('app:brand:origin-check', $commands, true));
        }
    }

    private function realScraper(): WebScraperService
    {
        return new WebScraperService($this->createMock(HttpClientInterface::class), new UrlFilter(''));
    }
}
