<?php

declare(strict_types=1);

/**
 * Срез Instagram @wearbaseru: аккаунт (Graph API) + рилсы (снимки social_post_metric). Только чтение.
 * Запуск из корня проекта, где есть vendor/ и .env.local:
 *   /opt/homebrew/bin/php -d memory_limit=512M .claude/skills/ig-stats/ig_stats.php [--days=30] [--split=YYYY-MM-DD]
 * --split — сравнить brand_reels до и после даты (перестановочный тест).
 */

$root = getcwd();
if (!is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "Запускать из корня проекта (нет vendor/autoload.php)\n");
    exit(1);
}
require $root.'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($root.'/.env');

$opt = getopt('', ['days:', 'split:']);
$days = min(30, max(1, (int) ($opt['days'] ?? 30))); // Graph API: окно не длиннее 30 дней
const CHANNEL = 5;
$msk = new DateTimeZone('Europe/Moscow');

$kernel = new App\Kernel('dev', false);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine')->getConnection();

// ---------- аккаунт ----------
$token = (new App\Service\SecretCipher($_ENV['PAYMENT_SECRET_KEY']))
    ->decrypt((string) $db->fetchOne('SELECT token_enc FROM social_channel WHERE id='.CHANNEL));
$http = Symfony\Component\HttpClient\HttpClient::create(['timeout' => 40]);
// request() не ждёт ответа: запросы уходят параллельно, ждём только в $read.
$send = static fn (string $path, array $query) => $http->request('GET', 'https://graph.instagram.com/v22.0/'.$path, ['query' => $query + ['access_token' => $token]]);
$read = static function ($response) use ($token): array {
    try {
        return $response->toArray(false);
    } catch (Throwable $e) {
        return ['error' => ['message' => str_replace([$token, rawurlencode($token)], '***', $e->getMessage())]];
    }
};

$today = new DateTimeImmutable('today', $msk);
$since = $today->modify('-'.($days - 1).' days');
$windows = [
    [$since->modify("-$days days"), $since],
    [$since, $today->modify('+1 day')],
];

echo '# Срез '.(new DateTimeImmutable('now', $msk))->format('Y-m-d H:i')." МСК\n\n## Аккаунт\n";
$me = $read($send('me', ['fields' => 'user_id,username,followers_count,follows_count,media_count']));
if (isset($me['error'])) {
    echo 'ОШИБКА API: '.$me['error']['message']."\n";
} else {
    printf("@%s: подписчики %d, подписки %d, публикаций %d\n\n", $me['username'], $me['followers_count'], $me['follows_count'], $me['media_count']);
    $label = static fn (array $w): string => $w[0]->format('d.m').'–'.$w[1]->modify('-1 day')->format('d.m');
    echo '| Метрика | '.$label($windows[0]).' | '.$label($windows[1])." |\n|---|---|---|\n";
    $pending = [];
    foreach (['reach', 'views', 'profile_views', 'profile_links_taps', 'website_clicks', 'accounts_engaged', 'likes', 'comments', 'saves', 'shares'] as $metric) {
        foreach ($windows as [$a, $b]) {
            $pending[$metric][] = $send($me['user_id'].'/insights', [
                'metric' => $metric, 'period' => 'day', 'metric_type' => 'total_value',
                'since' => $a->getTimestamp(), 'until' => min(time(), $b->getTimestamp()),
            ]);
        }
    }
    foreach ($pending as $metric => $responses) {
        $cells = [];
        foreach ($responses as $response) {
            $r = $read($response);
            $cells[] = isset($r['error']) ? 'ошибка: '.$r['error']['message'] : ($r['data'][0]['total_value']['value'] ?? '—');
        }
        echo "| $metric | ".implode(' | ', $cells)." |\n";
    }
}

// ---------- рилсы: первый снимок на возрасте ≥72 ч (к 48 ч набирается 99% просмотров) ----------
$rows = $db->fetchAllAssociative(
    "SELECT p.id, p.rubric, p.script_key, p.duration_ms, p.published_at, b.title brand,
            l.reach, l.likes, l.saves, l.shares, m.views v72, m.avg_watch_ms w72
     FROM social_post p
     LEFT JOIN brand b ON b.id = p.brand_id
     LEFT JOIN social_post_metric l ON l.id = (SELECT MAX(x.id) FROM social_post_metric x WHERE x.post_id = p.id)
     LEFT JOIN social_post_metric m ON m.id = (SELECT MIN(x.id) FROM social_post_metric x WHERE x.post_id = p.id AND x.measured_at >= p.published_at + INTERVAL 72 HOUR)
     WHERE p.channel_id = ".CHANNEL." AND p.status = 'published' AND p.media_type = 'reels'
     ORDER BY p.published_at"
);

$median = static function (array $v): float {
    sort($v);
    $n = count($v);

    return $n === 0 ? 0.0 : ($v[intdiv($n - 1, 2)] + $v[intdiv($n, 2)]) / 2;
};
$logs = static fn (array $v): array => array_map(static fn ($x): float => log(1 + $x), $v);
$gm = static fn (array $v): float => $v === [] ? 0.0 : exp(array_sum($logs($v)) / count($v)) - 1;
// Перестановочный тест на log(1+просмотры), 20 000 перестановок.
$perm = static function (array $a, array $b) use ($logs): string {
    mt_srand(1);
    $n = count($a);
    $all = array_merge($logs($a), $logs($b));
    $diff = static fn (array $z): float => abs(array_sum(array_slice($z, 0, $n)) / $n - array_sum(array_slice($z, $n)) / (count($z) - $n));
    $observed = $diff($all);
    $hits = 0;
    for ($i = 0; $i < 20000; ++$i) {
        shuffle($all);
        $hits += $diff($all) >= $observed - 1e-12 ? 1 : 0;
    }

    return $hits < 2 ? 'p≤0.0001' : sprintf('p=%.4f', $hits / 20000);
};
$v72 = static fn (array $ps): array => array_map('intval', array_values(array_filter(array_column($ps, 'v72'), static fn ($v) => $v !== null)));
$line = static function (string $name, array $ps) use ($median, $gm, $v72): void {
    $v = $v72($ps);
    $wr = [];
    foreach ($ps as $p) {
        if ($p['w72'] !== null && $p['duration_ms'] > 0) {
            $wr[] = $p['w72'] / $p['duration_ms'];
        }
    }
    printf("| %s | %d | %d | %s | %s | %s | %d | %d | %s | %d | %d/%d/%d |\n", $name, count($ps), count($v),
        $v ? $median($v) : '—', $v ? round($gm($v), 1) : '—', $v ? max($v) : '—',
        count(array_filter($v, static fn ($x) => $x >= 50)), count(array_filter($v, static fn ($x) => $x < 10)),
        $wr ? round($median($wr), 2) : '—', array_sum(array_column($ps, 'reach')),
        array_sum(array_column($ps, 'likes')), array_sum(array_column($ps, 'saves')), array_sum(array_column($ps, 'shares')));
};
$head = "| Группа | n | созрело | медиана | геом. ср. | макс | ≥50 | <10 | досмотр | охват (сумма) | лайки/сохр./репосты |\n|---|---|---|---|---|---|---|---|---|---|---|\n";
$between = static fn (string $a, string $b): array => array_values(array_filter($rows, static fn ($p) => $p['published_at'] >= $a && $p['published_at'] < $b));

foreach ($windows as [$a, $b]) {
    echo "\n## Рилсы ".$a->format('Y-m-d').' … '.$b->modify('-1 day')->format('Y-m-d')." (просмотры на 72 ч)\n".$head;
    $groups = [];
    foreach ($between($a->format('Y-m-d'), $b->format('Y-m-d')) as $p) {
        $groups[$p['rubric']][] = $p;
    }
    foreach ($groups as $name => $ps) {
        $line($name, $ps);
    }
    $x = $v72($groups['wardrobe_reels'] ?? []);
    $y = $v72($groups['brand_reels'] ?? []);
    if (count($x) >= 3 && count($y) >= 3) {
        printf("\nwardrobe / brand: ×%.2f, %s\n", $gm($x) / max($gm($y), 0.1), $perm($x, $y));
    }
}

echo "\n## brand_reels по неделям (с понедельника)\n".$head;
$weeks = [];
foreach ($between($today->modify('monday this week')->modify('-84 days')->format('Y-m-d'), '9999') as $p) {
    if ($p['rubric'] === 'brand_reels') {
        $weeks[(new DateTimeImmutable($p['published_at']))->modify('monday this week')->format('Y-m-d')][] = $p;
    }
}
foreach ($weeks as $name => $ps) {
    $line($name, $ps);
}

if (isset($opt['split'])) {
    $brand = array_filter($between($windows[0][0]->format('Y-m-d'), '9999'), static fn ($p) => $p['rubric'] === 'brand_reels');
    $before = $v72(array_filter($brand, static fn ($p) => $p['published_at'] < $opt['split']));
    $after = $v72(array_filter($brand, static fn ($p) => $p['published_at'] >= $opt['split']));
    if (count($before) >= 3 && count($after) >= 3) {
        printf("\nbrand_reels до/после %s: медиана %s (n=%d) → %s (n=%d), %s\n", $opt['split'], $median($before), count($before), $median($after), count($after), $perm($before, $after));
    }
}

echo "\n## Топ-5 и худшие-5 текущего окна (созревшие)\n| id | вышел | рубрика | бренд / шаблон | просмотры 72 ч |\n|---|---|---|---|---|\n";
$mature = array_values(array_filter($between($since->format('Y-m-d'), '9999'), static fn ($p) => $p['v72'] !== null));
usort($mature, static fn ($a, $b) => $b['v72'] <=> $a['v72']);
$show = count($mature) > 10 ? array_merge(array_slice($mature, 0, 5), array_slice($mature, -5)) : $mature;
foreach ($show as $p) {
    printf("| %d | %s | %s | %s | %d |\n", $p['id'], substr($p['published_at'], 0, 16), $p['rubric'], $p['brand'] ?? $p['script_key'], $p['v72']);
}

// ---------- выпуск и учёт ----------
echo "\n## Выпуск\n";
$last = $db->fetchOne('SELECT MAX(x.measured_at) FROM social_post_metric x JOIN social_post p ON p.id = x.post_id WHERE p.channel_id = '.CHANNEL);
echo "- последний снимок метрик: $last\n";
$published = array_flip(array_map(static fn ($p) => substr($p['published_at'], 0, 10), $rows));
$silent = [];
for ($d = $since; $d < $today; $d = $d->modify('+1 day')) {
    if (!isset($published[$d->format('Y-m-d')])) {
        $silent[] = $d->format('d.m');
    }
}
echo '- дни без рилсов в окне: '.($silent ? count($silent).' ('.implode(', ', $silent).')' : '0')."\n";
foreach ($db->fetchAllAssociative("SELECT rubric, LEFT(last_error, 60) err, COUNT(*) c FROM social_post WHERE channel_id = ".CHANNEL." AND status = 'publish_failed' AND scheduled_at >= ? GROUP BY rubric, err", [$since->format('Y-m-d')]) as $f) {
    echo "- сбой публикации: {$f['rubric']} × {$f['c']} — {$f['err']}\n";
}
foreach ($db->fetchAllAssociative("SELECT rubric, COUNT(*) c, MIN(scheduled_at) a, MAX(scheduled_at) b FROM social_post WHERE channel_id = ".CHANNEL." AND status IN ('scheduled', 'handed_off') GROUP BY rubric") as $f) {
    echo "- очередь: {$f['rubric']} × {$f['c']}, {$f['a']} … {$f['b']}\n";
}
foreach ($db->fetchAllAssociative("SELECT command, last_run_at, last_exit_code FROM scheduled_command WHERE enabled = 1 AND command REGEXP 'social:(publish-tick|collect-metrics|ingest-clicks|wardrobe-reels-daily|generate)'") as $c) {
    echo '- крон '.strtok($c['command'], ' ').": последний запуск {$c['last_run_at']}, код {$c['last_exit_code']}\n";
}
