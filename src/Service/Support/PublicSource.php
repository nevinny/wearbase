<?php

declare(strict_types=1);

namespace App\Service\Support;

final class PublicSource
{
    public static function allows(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')) {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && !isset($parts['user']) && !isset($parts['port'])
            && preg_match('/\.[a-z]{2,63}$/D', $host)
            && !preg_match('/\.(local|internal|lan|localhost|home|arpa)$/D', $host)
            && !preg_match('~\.svgz?(?:/|$)~i', rawurldecode($parts['path'] ?? ''));
    }

    // Фиксируем проверенный адрес на время запроса, в том числе при смене DNS.
    public static function options(string $url): ?array
    {
        if (!self::allows($url)) {
            return null;
        }
        $host = strtolower(parse_url($url, PHP_URL_HOST));
        $addresses = gethostbynamel($host . '.');
        if (!$addresses) {
            return null;
        }
        foreach ($addresses as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
        }

        return ['resolve' => [$host => $addresses[0]], 'no_proxy' => '*', 'max_redirects' => 0];
    }
}
