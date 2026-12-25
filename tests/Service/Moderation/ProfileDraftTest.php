<?php

declare(strict_types=1);

namespace App\Tests\Service\Moderation;

use App\Entity\BrandModeration;
use App\Service\Agent\BrandIngestService;
use App\Service\BrandLinkGraphService;
use App\Service\ContactVerifier;
use App\Service\Moderation\ApplicationMatcher;
use App\Service\UrlFilter;
use App\Service\WebScraperService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProfileDraftTest extends TestCase
{
    public function testOnlyConfirmedEvidenceProducesSourcedDraft(): void
    {
        $matcher = new ApplicationMatcher();
        $url = 'https://atelier.example/';
        $pages = [compact('url') + ['html' => <<<'HTML'
            <h1>Atelier</h1><a href="mailto:info@atelier.example">Email</a>
            <script type="application/ld+json">
            {"@type":"Organization","foundingDate":"2019-01-01","logo":"https://atelier.example/logo.png",
            "description":"Локальная марка","address":{"addressLocality":"Пермь","streetAddress":"Мира 5"},
            "telephone":"+79001112233","style":"casual","category":"Платья","collection":"Весна",
            "sameAs":["https://vk.com/atelier","http://127.0.0.1/","javascript:alert(1)"]}
            </script>
            HTML]];
        $other = $matcher->evaluate(['title' => 'Atelier'], $pages, 'atelier.example', null);
        self::assertSame([], $matcher->suggestions($other, $pages, []));
        $match = $matcher->evaluate(['title' => 'Atelier', 'email' => 'info@atelier.example'], $pages, 'atelier.example', null);
        $rows = $matcher->suggestions($match, $pages, []);
        $rows[] = ['field' => 'city', 'source' => 'https://another.example/', 'value' => 'Москва'];
        $review = (new BrandModeration())->setIdentityMatch($match['identity_match'])->setEvidence($match['evidence']);
        $ingest = new BrandIngestService($this->createStub(EntityManagerInterface::class), '', $this->createStub(BrandLinkGraphService::class), 3600);
        $ingest->stageSuggestions($review, $rows);
        $draft = $review->getSuggestions();
        self::assertEqualsCanonicalizing(['city', 'address', 'phone', 'email', 'description', 'link', 'logo',
            'style', 'category', 'collection', 'foundingYear'], array_column($draft, 'field'));
        self::assertSame(['Пермь', '2019', 'https://vk.com/atelier', 'https://atelier.example/logo.png'],
            array_map(fn ($key) => array_column($draft, 'value', 'field')[$key], ['city', 'foundingYear', 'link', 'logo']));
        foreach ($draft as $row) {
            self::assertSame($url, $row['source']);
            self::assertTrue($row['review']);
        }
        $pages[0]['html'] = str_replace('logo.png', 'logo.svg', $pages[0]['html']);
        self::assertNotContains('logo', array_column($matcher->suggestions($match, $pages, []), 'field'));
    }

    #[RunInSeparateProcess]
    public function testRejectsInternalDnsAndNeverFollowsRedirects(): void
    {
        require __DIR__ . '/fixtures/dns.php';
        $http = new MockHttpClient(function ($method, $url, $options) {
            self::assertSame('https://atelier.example/', $url);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame('93.184.216.34', $options['resolve']['atelier.example']);
            return new MockResponse('redirect', ['http_code' => 302, 'response_headers' => ['location: http://localhost/']]);
        });
        $scraper = new WebScraperService($http, new UrlFilter());
        $verifier = new ContactVerifier($http);
        foreach (['http://127.0.0.1/', 'http://[::1]/', 'http://2130706433/', 'https://mixed.example/',
            'https://user@atelier.example/', 'http://atelier.example/logo.svg?q', 'file:///tmp/a'] as $url) {
            self::assertNull($scraper->fetch($url, true));
            self::assertFalse($verifier->verifyUrl($url, true));
        }
        self::assertSame(0, $http->getRequestsCount());
        self::assertSame('', $scraper->fetch('https://atelier.example/', true)['html']);
        self::assertSame(1, $http->getRequestsCount());
    }
}
