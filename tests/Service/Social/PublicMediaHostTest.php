<?php

declare(strict_types=1);

namespace App\Tests\Service\Social;

use App\Service\Social\PublicMediaHost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublicMediaHostTest extends TestCase
{
    public static function responses(): iterable
    {
        yield 'Caddy без маршрута' => [404, '', 0, false];
        yield 'HTML вместо ролика' => [200, 'text/html', filesize(__FILE__), false];
        yield 'неполный ролик' => [200, 'video/mp4', 42, false];
        yield 'ролик доступен' => [200, 'video/mp4', filesize(__FILE__), true];
    }

    #[DataProvider('responses')]
    public function testVerifiedUrl(int $status, string $type, int $size, bool $valid): void
    {
        $client = new MockHttpClient(static function (string $method, string $url) use ($status, $type, $size): MockResponse {
            self::assertSame('HEAD', $method);
            self::assertSame('http://media.example/PublicMediaHostTest.php', $url);

            return new MockResponse('', [
                'http_code' => $status,
                'response_headers' => ["Content-Type: {$type}", "Content-Length: {$size}"],
            ]);
        });
        $host = new PublicMediaHost($client, __DIR__, 'host:/media/', 'http://media.example/');
        if (!$valid) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("HTTP {$status}");
        }

        $url = (new \ReflectionMethod($host, 'verifiedUrl'))->invoke($host, __FILE__, 'video/mp4');
        self::assertSame('http://media.example/PublicMediaHostTest.php', $url);
    }
}
