<?php

namespace App\Controller;

use App\Service\Support\LinkTypeClassifier;
use App\Repository\BrandTrafficRepository;
use App\Controller\Brands\BrandsController;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Трекинг исходящих переходов на ссылки бренда (сайт/соцсети/маркетплейсы).
 *
 * Зачем: в эпоху AI-выдачи (zero-click) единственная защищаемая ценность каталога —
 * ДОКАЗУЕМЫЙ реферальный клик к бренду. Прокладка /go/{id} измеряет его и копит
 * brand.outbound_click_count (популярность) + append-only лог brand_outbound_click.
 *
 * Stateless, PUBLIC_ACCESS (^/go в security.yaml), без CSRF — как outreach-трекинг.
 * Open-redirect НЕВОЗМОЖЕН: цель берётся из БД по id ссылки, а не из query.
 * Горячий путь — нативный SQL. Боты редиректятся, но НЕ учитываются.
 */
class OutboundClickController extends AbstractController
{
    private const BOT_UA = '~(GoogleImageProxy|YahooMailProxy|bot|crawler|spider|preview|monitor|HeadlessChrome|python-requests|curl)~i';

    private function human(Request $request): bool
    {
        $ua = trim((string) $request->headers->get('User-Agent'));

        return $ua !== '' && !preg_match(self::BOT_UA, $ua)
            && !$request->isMethod('HEAD') && !str_contains((string) $request->headers->get('Sec-Purpose'), 'prefetch');
    }

    #[Route('/brand-data/traffic/{event}', name: 'brand_traffic', methods: ['POST'],
        requirements: ['event' => 'catalog_impression|page_view'])]
    public function event(string $event, Request $request, BrandTrafficRepository $traffic, RateLimiterFactory $brandEventLimiter): Response
    {
        if (!$this->human($request) || $request->headers->get('Sec-Fetch-Site', 'same-origin') !== 'same-origin') {
            return new Response('', 204);
        }
        if (!$brandEventLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return new Response('', 429);
        }
        if ($request->getContentTypeFormat() !== 'json') {
            return new Response('', 415);
        }
        $ids = $request->toArray();
        if (!$ids || count($ids) > BrandsController::PAGE_SIZE || !array_is_list($ids) || ($event === BrandTrafficRepository::PAGE && count($ids) !== 1)
            || array_filter($ids, static fn ($id) => !is_int($id) || $id <= 0)) {
            return new Response('', 400);
        }
        $traffic->record($event, array_unique($ids));

        return new Response('', 204);
    }

    #[Route('/go/{id}', name: 'brand_outbound_click', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function go(int $id, Request $request, Connection $db, RateLimiterFactory $outboundClickLimiter): Response
    {
        if (!$outboundClickLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return new Response('Too many requests', 429);
        }

        // Цель и бренд — из БД (open-redirect невозможен). Только активный бренд: скрытые/удалённые не редиректим.
        $row = $db->fetchAssociative(
            "SELECT bl.link_url, bl.brand_id, b.status
               FROM brand_link bl
               JOIN brand b ON b.id = bl.brand_id
              WHERE bl.id = :id AND bl.status = 'active'",
            ['id' => $id],
        );

        if ($row === false || empty($row['link_url']) || $row['status'] !== 'active') {
            return new RedirectResponse('https://wearbase.ru/ru/');
        }

        $url = (string) $row['link_url'];

        // Боты (превью/сканеры) переходят, но не искажают статистику.
        if ($this->human($request)) {
            $ua = (string) $request->headers->get('User-Agent', '');
            $ref = $request->headers->get('Referer');

            $created = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $db->executeStatement(
                'INSERT INTO brand_outbound_click
                    (brand_id, brand_link_id, link_type, target_host, locale, referer, ua_hash, created_at)
                 VALUES (:brand_id, :link_id, :type, :host, :locale, :referer, :ua, :created)',
                [
                    'brand_id' => (int) $row['brand_id'],
                    'link_id'  => $id,
                    'created'  => $created,
                    'type'     => LinkTypeClassifier::classify($url),
                    'host'     => mb_substr((string) parse_url($url, PHP_URL_HOST), 0, 255) ?: null,
                    'locale'   => $request->getLocale(),
                    'referer'  => $ref !== null ? mb_substr($ref, 0, 255) : null,
                    'ua'       => $ua !== '' ? hash('sha256', $ua) : null,
                ],
            );
            $db->executeStatement(
                'UPDATE brand SET outbound_click_count = outbound_click_count + 1 WHERE id = :id',
                ['id' => (int) $row['brand_id']],
            );
            $db->executeStatement("UPDATE brand_moderation SET first_click_at=?
                WHERE brand_id=? AND observed=1 AND source='self_register' AND first_click_at IS NULL",
                [$created, $row['brand_id']]);
        }

        $resp = new RedirectResponse($url, 302);
        $resp->headers->set('X-Robots-Tag', 'noindex');         // прокладка не должна индексироваться
        $resp->headers->set('Referrer-Policy', 'no-referrer');  // не утекать наш URL бренду как referer

        return $resp;
    }
}
