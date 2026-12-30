<?php

namespace App\Controller\Api;

use App\Entity\Brand;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Repository\ProductRepository;
use App\Service\Agent\BrandIngestService;
use App\Service\Campaign\NewYearTracking;
use App\Service\Moderation\ModerationPolicy;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Агент-API (прод): приём готового контента брендов от локального агента-генератора
 * (app:brand:push). Прод НЕ видит LAN генератора — все данные (включая логотип
 * base64) едут в payload.
 *
 * Auth (паттерн платёжных вебхуков, firewall'ы не трогаем):
 *  - X-Agent-Token: <AGENT_API_TOKEN>                       (hash_equals; заголовок
 *    Authorization срезается nginx/Apache без спец-конфига — поэтому кастомный)
 *  - X-Signature: hex(hmac-sha256(body, AGENT_API_SECRET))  (подпись тела)
 * Rate limit: framework.rate_limiter.agent_api (429 при превышении).
 *
 * Формат POST /api/v1/brands/upsert (application/json):
 * {
 *   "slug": "...", "title": "...", "city": "...",
 *   "description": "...", "anons": "...",
 *   "meta": {"title": "...", "description": "...", "keywords": "..."},
 *   "contacts": {"email": "...", "phone": "...", "address": "..."},
 *   "keywords": [{"keyword": "...", "type": "origin|related", "monthly_shows": 120}],
 *   "faq": [{"question": "...", "answer": "...", "position": 0}],
 *   "links": [{"type": "website", "url": "https://..."}],
 *   "attributes": [{"name": "Стиль", "value": "Кэжуал"}],
 *   "stores": [{"address": "ул. Тверская, 1", "city": "Москва", "phone": "+7...", "workHours": "пн–пт 10–20"}],
 *   "related": [{"slug": "12storeez", "position": 1, "source": "embedding"}],  // жёсткий граф перелинковки; неизвестные slug'и скипаются
 *   "logo": {"filename": "logo.png", "content_base64": "..."},
 *   "external_id": 6203,        // dev brand.id — только аудит/лог
 *   "agent_sync_version": 3        // ≤ текущей версии на проде → skipped
 * }
 */
#[Route('/api/v1')]
class BrandIngestController extends AbstractController
{
    private const MAX_BODY_BYTES = 12 * 1024 * 1024; // логотип base64 + контент

    public function __construct(
        #[Autowire('%env(default::AGENT_API_TOKEN)%')]
        private readonly ?string $apiToken,
        #[Autowire('%env(default::AGENT_API_SECRET)%')]
        private readonly ?string $apiSecret,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/brands/upsert', name: 'api_brand_upsert', methods: ['POST'])]
    public function upsert(
        Request $request,
        BrandIngestService $ingest,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter)) !== null) {
            return $deny;
        }

        $body = (string) $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return $this->json(['error' => 'payload too large'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'invalid json'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $ingest->upsert($payload);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            $this->logger->error('agent-api upsert failed', [
                'slug' => $payload['slug'] ?? null,
                'external_id' => $payload['external_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => 'internal error'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->logger->info('agent-api upsert', [
            'slug' => $payload['slug'] ?? null,
            'external_id' => $payload['external_id'] ?? null,
            'result' => $result['status'],
        ]);

        return $this->json($result);
    }

    /**
     * Снятие бренда с публикации (point 1 чистки прода): админ-кнопка «⊘ Скрыть»
     * в /admin/rag/review дёргает этот endpoint. Та же auth, что у upsert
     * (X-Agent-Token + HMAC-подпись тела). Soft — статус в Disabled, не delete.
     *
     * Тело (application/json): {"slug": "..."} либо {"brand_id": N}.
     * Ответ: {"status":"unpublished","brand_id":N} | {"status":"not_found","brand_id":null}.
     */
    #[Route('/brands/unpublish', name: 'api_brand_unpublish', methods: ['POST'])]
    public function unpublish(
        Request $request,
        BrandIngestService $ingest,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter)) !== null) {
            return $deny;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'invalid json'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $ingest->unpublish($payload);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            $this->logger->error('agent-api unpublish failed', [
                'slug'     => $payload['slug'] ?? null,
                'brand_id' => $payload['brand_id'] ?? null,
                'error'    => $e->getMessage(),
            ]);

            return $this->json(['error' => 'internal error'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->logger->info('agent-api unpublish', [
            'slug'   => $payload['slug'] ?? null,
            'result' => $result['status'],
        ]);

        return $this->json($result);
    }

    /**
     * Приоритетная публикация (point: ручные/важные бренды). Активирует бренд сразу,
     * минуя случайную выборку дрип-крона; published_at учитывается в дневном таргете
     * ramp'а. Та же auth, что у upsert/unpublish (X-Agent-Token + HMAC-подпись тела).
     *
     * Тело (application/json): {"slug": "..."} либо {"brand_id": N}.
     * Ответ: {"status":"published|already_published|not_found","brand_id":N,"url":"..."}.
     */
    #[Route('/brands/publish', name: 'api_brand_publish', methods: ['POST'])]
    public function publish(
        Request $request,
        BrandIngestService $ingest,
        RateLimiterFactory $agentApiLimiter,
        \App\Service\IndexNowPinger $indexNow,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter)) !== null) {
            return $deny;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'invalid json'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $ingest->publish($payload);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            $this->logger->error('agent-api publish failed', [
                'slug'     => $payload['slug'] ?? null,
                'brand_id' => $payload['brand_id'] ?? null,
                'error'    => $e->getMessage(),
            ]);

            return $this->json(['error' => 'internal error'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        // IndexNow — как в дрип-тике: мгновенный пинг Яндексу/Bing о новом URL.
        if ($result['status'] === 'published' && isset($result['url'])) {
            $indexNow->ping([$result['url']]);
        }

        $this->logger->info('agent-api publish', [
            'slug'   => $payload['slug'] ?? null,
            'result' => $result['status'],
        ]);

        return $this->json($result);
    }

    /**
     * Сигнал здоровья индексации Mac→прод: локальный синк Яндекс.Вебмастера считает multiplier
     * по динамике yandex_history (усваивает ли Яндекс новые страницы) и пушит сюда. Дрип на проде
     * читает drip_health и троттлит темп. Та же auth (X-Agent-Token + HMAC).
     */
    #[Route('/drip-health', name: 'api_drip_health', methods: ['POST'])]
    public function dripHealth(Request $request, RateLimiterFactory $agentApiLimiter, Connection $db): JsonResponse
    {
        if (($deny = $this->authorize($request, $agentApiLimiter)) !== null) {
            return $deny;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'invalid json'], Response::HTTP_BAD_REQUEST);
        }

        $multiplier = max(0.0, min(1.0, (float) ($payload['multiplier'] ?? 1.0)));
        $db->executeStatement(
            'INSERT INTO drip_health (id, multiplier, pages_in_search, note, updated_at)
             VALUES (1, :m, :p, :n, NOW())
             ON DUPLICATE KEY UPDATE multiplier = :m, pages_in_search = :p, note = :n, updated_at = NOW()',
            [
                'm' => $multiplier,
                'p' => isset($payload['pages_in_search']) ? (int) $payload['pages_in_search'] : null,
                'n' => mb_substr((string) ($payload['note'] ?? ''), 0, 255),
            ],
        );

        return $this->json(['status' => 'ok', 'multiplier' => $multiplier]);
    }

    /**
     * Обратный канал краудсорс-валидации (agent-pull: прод не достучится до LAN):
     * локальный агент поллит забракованные голосами точки и ре-обогащает их.
     */
    #[Route('/revalidation-queue', name: 'api_revalidation_queue', methods: ['GET'])]
    public function revalidationQueue(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $items = [];
        foreach ($em->getRepository(\App\Entity\BrandDatapoint::class)->findQueuedForRevalidation(100) as $dp) {
            $items[] = [
                'brand_slug'   => $dp->getBrand()?->getSlug(),
                'target_type'  => $dp->getTargetType(),
                'target_id'    => $dp->getTargetId(),
                'field'        => $dp->getField(),
                'reject_count' => $dp->getRejectCount(),
                'queued_at'    => $dp->getQueuedRevalidateAt()?->format(DATE_ATOM),
            ];
        }

        return $this->json(['items' => $items]);
    }

    /**
     * Статистика дрип-публикации + живой бизнес для dev-дашборда/советника
     * (эти данные живут ТОЛЬКО на проде: реальные юзеры, подписки, лиды, заказы).
     * SignalCollector на Mac читает отсюда — локальная dev-БД содержит лишь тестовые
     * подписки/лиды, поэтому бизнес-метрики берутся с прода, а не из dev.
     *
     * Блок publish_* — стабильный контракт. Блок бизнеса добавлен аддитивно и fail-safe:
     * если таблицы нет (сущность не деплоена) — соответствующее поле просто отсутствует.
     */
    #[Route('/publish-stats', name: 'api_publish_stats', methods: ['GET'])]
    public function publishStats(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $db = $em->getConnection();
        $todayMsk     = (new \DateTime('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
        $yesterdayMsk = (new \DateTime('yesterday', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');

        $out = [
            'published_total'     => (int) $db->fetchOne('SELECT COUNT(*) FROM brand WHERE published_at IS NOT NULL'),
            'published_today'     => (int) $db->fetchOne('SELECT COUNT(*) FROM brand WHERE published_at >= ?', [$todayMsk]),
            'published_yesterday' => (int) $db->fetchOne('SELECT COUNT(*) FROM brand WHERE published_at >= ? AND published_at < ?', [$yesterdayMsk, $todayMsk]),
            // queue_pending — реальные кандидаты дрипа (те же niche/origin-гейты, что
            // findDripCandidateIds); queue_raw — прежняя цифра без гейтов (с мусором niche=off).
            'queue_pending'       => $em->getRepository(Brand::class)->countDripCandidates(),
            'queue_raw'           => (int) $db->fetchOne("SELECT COUNT(*) FROM brand WHERE status='new' AND publish_pending=1"),
            'last_published'      => $db->fetchOne('SELECT MAX(published_at) FROM brand') ?: null,
            'active_total'        => (int) $db->fetchOne("SELECT COUNT(*) FROM brand WHERE status='active'"),
        ];

        // --- Живой бизнес (fail-safe: каждый блок отдельно, нет таблицы → поле пропускаем) ---

        // Каталог прода по статусам: brands_active|new|disabled|... (одним GROUP BY).
        // active_total выше оставлен как стабильный алиас brands_active. Fail-safe:
        // нет колонки status / таблицы brand → блок пропускаем.
        try {
            foreach ($db->fetchAllAssociative('SELECT status, COUNT(*) c FROM brand GROUP BY status') as $r) {
                $out['brands_' . $r['status']] = (int) $r['c'];
            }
        } catch (\Throwable) {
        }

        // Подписки по статусам: subscriptions_trial|active|past_due|cancelled|expired.
        try {
            foreach ($db->fetchAllAssociative('SELECT status, COUNT(*) c FROM subscription GROUP BY status') as $r) {
                $out['subscriptions_' . $r['status']] = (int) $r['c'];
            }
        } catch (\Throwable) {
        }

        // Лиды (те же таблицы, что SignalCollector читал локально).
        try {
            $out['leads_landing'] = (int) $db->fetchOne('SELECT COUNT(*) FROM landing_lead');
        } catch (\Throwable) {
        }
        try {
            $out['leads_newsletter'] = (int) $db->fetchOne('SELECT COUNT(*) FROM newsletter_subscriber');
        } catch (\Throwable) {
        }

        // Заказы: всего + созданные сегодня (МСК). Таблица `order` — зарезервированное слово.
        try {
            $out['orders_total'] = (int) $db->fetchOne('SELECT COUNT(*) FROM `order`');
            $out['orders_today'] = (int) $db->fetchOne('SELECT COUNT(*) FROM `order` WHERE created_at >= ?', [$todayMsk]);
        } catch (\Throwable) {
        }

        // Заявки на забор карточки бренда (BrandClaim) — реальная бизнес-конверсия
        // (не CTR механики карточки): по статусам + за неделю vs прошлую неделю.
        try {
            foreach ($db->fetchAllAssociative('SELECT status, COUNT(*) c FROM brand_claim GROUP BY status') as $r) {
                $out['brand_claims_' . $r['status']] = (int) $r['c'];
            }
            $weekAgoMsk = (new \DateTime('-7 days', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
            $twoWeeksAgoMsk = (new \DateTime('-14 days', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
            $out['brand_claims_this_week'] = (int) $db->fetchOne(
                'SELECT COUNT(*) FROM brand_claim WHERE created_at >= ?',
                [$weekAgoMsk],
            );
            $out['brand_claims_prev_week'] = (int) $db->fetchOne(
                'SELECT COUNT(*) FROM brand_claim WHERE created_at >= ? AND created_at < ?',
                [$twoWeeksAgoMsk, $weekAgoMsk],
            );
        } catch (\Throwable) {
        }

        // Модерация: снимок очереди для дайджеста (app:moderation:timeouts обслуживает
        // те же данные на проде, здесь — только чтение для дашборда/советника).
        try {
            $oldestQueued = $db->fetchOne("SELECT MIN(created_at) FROM brand_moderation WHERE status = 'queued'");
            $out['moderation'] = [
                'queued'             => (int) $db->fetchOne("SELECT COUNT(*) FROM brand_moderation WHERE status = 'queued'"),
                'oldest_queued_days' => $oldestQueued ? (int) floor((time() - strtotime((string) $oldestQueued)) / 86400) : 0,
                'reviewed_awaiting'  => (int) $db->fetchOne("SELECT COUNT(*) FROM brand_moderation WHERE status = 'reviewed' AND decided_at IS NULL"),
                'claims_pending'     => (int) $db->fetchOne("SELECT COUNT(*) FROM brand_claim WHERE status IN ('pending','email_verified')"),
            ];
        } catch (\Throwable) {
        }

        return $this->json($out);
    }

    /**
     * Вебхук SMTP-сервиса (RuSender): delivered/bounce/complaint/unsub/open/click. Токен
     * в query (Authorization срезается). Маппинг устойчив к форматам; hard bounce →
     * bounced_at (suppression), soft → last_error (retryable). Апдейты ПО EMAIL.
     *
     * Дедуп: реальный payload (var/log/webhook-payload.log, снят 02.07.2026) содержит
     * стабильный `eventId` на каждое событие — дедупим по нему через rusender_webhook_event
     * (иначе ретраи RuSender задвоили бы open_count/click_count; delivered/bounce и так
     * идемпотентны через COALESCE, но событие лучше обработать один раз).
     */
    #[Route('/email/webhook', name: 'api_email_webhook', methods: ['POST'])]
    public function emailWebhook(
        NewYearTracking $tracking,
        Request $request,
        EntityManagerInterface $em,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(default::OUTREACH_WEBHOOK_TOKEN)%')]
        ?string $webhookToken,
    ): JsonResponse {
        if ($webhookToken === null || trim($webhookToken) === ''
            || !hash_equals($webhookToken, (string) $request->query->get('token', ''))) {
            return $this->json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $raw = (string) $request->getContent();
        $p = json_decode($raw, true);
        if (!is_array($p)) {
            return $this->json(['error' => 'invalid json'], Response::HTTP_BAD_REQUEST);
        }
        // Диагностика формата: 34 вебхука RuSender прошли мимо маппинга молча (delivered_at
        // оставался NULL). Логируем каждый payload, пока номенклатура не подтверждена.
        // Прямо в файл: monolog-prod на хостинге не пишет app-канал (var/log/prod.log нет).
        @file_put_contents(\dirname(__DIR__, 3) . '/var/log/webhook-payload.log',
            date('c') . ' ' . mb_substr($raw, 0, 2000) . "\n", FILE_APPEND);
        $this->logger->info('rusender webhook payload', ['body' => mb_substr($raw, 0, 2000)]);
        $events = isset($p['type']) || isset($p['event']) ? [$p] : ($p['events'] ?? $p['data'] ?? [$p]);

        $db = $em->getConnection();
        foreach ($events as $e) {
            if (!is_array($e)) {
                continue;
            }
            // Фактический формат RuSender (снят с прода 02.07.2026, var/log/webhook-payload.log):
            // {"count":1,"events":[{"eventId":"...","trigger":"external_mail.delivered","occurredAt":"...","payload":{"email":"..."}}]}
            $type   = strtolower((string) ($e['trigger'] ?? $e['type'] ?? $e['event'] ?? $e['eventType'] ?? ''));
            $email  = (string) ($e['payload']['email'] ?? $e['email'] ?? $e['recipient'] ?? $e['to'] ?? ($e['data']['email'] ?? ''));
            $reason = mb_substr((string) ($e['reason'] ?? $e['description'] ?? $e['bounceType'] ?? ''), 0, 500);
            $taskId = (string) ($e['payload']['taskId'] ?? $e['taskId'] ?? '');
            if ($tracking->providerEvent($taskId, $type, $email) || $email === '') {
                continue;
            }

            // Дедуп по eventId (rusender_webhook_event.event_id UNIQUE): INSERT IGNORE —
            // если строка уже была (ретрай), affected rows = 0, событие пропускаем.
            $eventId = (string) ($e['eventId'] ?? '');
            if ($eventId !== '') {
                $inserted = $db->executeStatement(
                    'INSERT IGNORE INTO rusender_webhook_event (event_id, trigger_name) VALUES (:id, :t)',
                    ['id' => $eventId, 't' => mb_substr($type, 0, 64)],
                );
                if ($inserted === 0) {
                    continue;
                }
            }

            // Номенклатура RuSender (рус.) + универсальные англ. кандидаты.
            $isPermanent = str_contains($type, 'hard') || str_contains($reason, 'permanent') || preg_match('~\b5\.\d\.\d~', $reason);
            if ((str_contains($type, 'bounce') && $isPermanent)
                || in_array($type, ['failed', 'dropped', 'rejected', 'undeliverable'], true)
                || str_contains($type, 'не существует') || str_contains($type, 'not_exist') || str_contains($type, 'unknown_user')) {
                $db->executeStatement('UPDATE brand_outreach SET bounced_at = COALESCE(bounced_at, NOW()) WHERE email = :e', ['e' => $email]);
            } elseif (str_contains($type, 'bounce') || str_contains($type, 'deferred') || str_contains($type, 'undeliver')
                || str_contains($type, 'переполнен') || str_contains($type, 'недоступен')
                || str_contains($type, 'overflow') || str_contains($type, 'unavailable')) {
                $db->executeStatement('UPDATE brand_outreach SET last_error = :r WHERE email = :e', ['r' => 'soft bounce: ' . ($reason ?: $type), 'e' => $email]);
            } elseif (str_contains($type, 'complain') || str_contains($type, 'spam') || str_contains($type, 'abuse') || str_contains($type, 'жалоба')
                || str_contains($type, 'unsub') || str_contains($type, 'optout') || str_contains($type, 'отписка')) {
                $db->executeStatement('UPDATE brand_outreach SET unsubscribed_at = COALESCE(unsubscribed_at, NOW()) WHERE email = :e', ['e' => $email]);
            } elseif (str_contains($type, 'deliver') || str_contains($type, 'доставлено')) {
                $db->executeStatement('UPDATE brand_outreach SET delivered_at = COALESCE(delivered_at, NOW()) WHERE email = :e', ['e' => $email]);
            } elseif (str_contains($type, 'click') || str_contains($type, 'клик')) {
                $db->executeStatement(
                    'UPDATE brand_outreach SET click_count = click_count + 1, first_clicked_at = COALESCE(first_clicked_at, NOW()) WHERE email = :e',
                    ['e' => $email],
                );
            } elseif (str_contains($type, 'open') || str_contains($type, 'открыт')) {
                $db->executeStatement(
                    'UPDATE brand_outreach SET open_count = open_count + 1, first_opened_at = COALESCE(first_opened_at, NOW()) WHERE email = :e',
                    ['e' => $email],
                );
            }
        }

        return $this->json(['ok' => true]); // всегда 200 на валидный токен — иначе сервис ретраит
    }

    /** Воронка активации для dev-дашборда/отчёта: когорты отправки 7/14/30д (нарастающие окна). */
    #[Route('/outreach-stats', name: 'api_outreach_stats', methods: ['GET'])]
    public function outreachStats(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $rows = $em->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT d.label,
                   COUNT(*)                                        AS sent,
                   SUM(o.delivered_at IS NOT NULL)                 AS delivered,
                   SUM(o.first_opened_at  IS NOT NULL)             AS opened,
                   SUM(o.first_clicked_at IS NOT NULL)             AS clicked,
                   SUM(EXISTS(SELECT 1 FROM brand_claim c
                              WHERE c.brand_id = o.brand_id AND c.created_at > o.sent_at)) AS claimed,
                   SUM(EXISTS(SELECT 1 FROM subscription s
                              WHERE s.brand_id = o.brand_id AND s.created_at > o.sent_at)) AS subscribed,
                   SUM(o.unsubscribed_at IS NOT NULL)              AS unsubscribed,
                   SUM(o.bounced_at IS NOT NULL)                   AS bounced
            FROM (SELECT 7 AS days, '7d' AS label
                  UNION ALL SELECT 14, '14d'
                  UNION ALL SELECT 30, '30d') d
            JOIN brand_outreach o
              ON o.sent_at IS NOT NULL AND o.sent_at >= (NOW() - INTERVAL d.days DAY)
            GROUP BY d.label, d.days
            ORDER BY d.days
        SQL);

        return $this->json(['cohorts' => $rows, 'note' => 'окна нарастающие (7⊂14⊂30); KPI — клики, opens завышены']);
    }

    /**
     * Исходящие клики /go/ по брендам за 2 недели (conversion-loop): dev считает сквозную
     * конверсию карточки (поисковые клики GSC локально vs исходящие клики отсюда) — реальные
     * посетители и клики живут ТОЛЬКО на проде, dev тянет агрегат по slug (id брендов не
     * совпадают между dev/прод, матчинг по slug — тот же паттерн, что publishedRecent()).
     * Два окна одним запросом: this = 0-7д, prev = 7-14д (сравнение неделя-к-неделе).
     */
    #[Route('/outbound-click-stats', name: 'api_outbound_click_stats', methods: ['GET'])]
    public function outboundClickStats(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $rows = $em->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT b.slug,
                   SUM(CASE WHEN c.created_at >= NOW() - INTERVAL 7 DAY THEN 1 ELSE 0 END) AS clicks_this_week,
                   SUM(CASE WHEN c.created_at >= NOW() - INTERVAL 14 DAY
                             AND c.created_at <  NOW() - INTERVAL 7 DAY THEN 1 ELSE 0 END) AS clicks_prev_week
            FROM brand_outbound_click c
            JOIN brand b ON b.id = c.brand_id
            WHERE c.created_at >= NOW() - INTERVAL 14 DAY
            GROUP BY b.slug
        SQL);

        return $this->json(['window_days' => 7, 'items' => $rows]);
    }

    /**
     * Статьи блога (для pull-конвейера closed-loop «индексация→Дзен»): `app:seo:publish-blog`
     * публикует статьи НА ПРОДЕ, а GSC-вотчер (checkBlogIndex в SyncGscCommand) живёт на Mac
     * и читает локальную таблицу article — без синка она стейл. `app:blog:pull-articles`
     * (Mac) тянет сюда раз в день. indexed_at/indexed_notified_at НЕ отдаём — авторитет по
     * ним локальный (Mac), прод их не ведёт.
     */
    #[Route('/blog-articles', name: 'api_blog_articles', methods: ['GET'])]
    public function blogArticles(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $rows = $em->getConnection()->fetchAllAssociative(
            'SELECT id, slug, locale, title, source_file, status, published_at, created_at, updated_at
             FROM article ORDER BY id ASC LIMIT 1000',
        );

        return $this->json(['items' => $rows]);
    }

    #[Route('/brands/{slug}/status', name: 'api_brand_status', methods: ['GET'])]
    public function status(
        string $slug,
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $brand = $em->getRepository(Brand::class)->findOneBy(['slug' => $slug]);
        if ($brand === null) {
            return $this->json(['exists' => false]);
        }

        return $this->json([
            'exists'          => true,
            'status'          => $brand->getStatus(),
            'publish_pending' => $brand->isPublishPending(),
            'published_at'    => $brand->getPublishedAt()?->format(DATE_ATOM),
            'agent_sync_version' => $brand->getAgentSyncVersion(),
        ]);
    }

    #[Route('/brands/reels/result', name: 'api_brand_reels_result', methods: ['POST'])]
    public function reelsResult(Request $request, RateLimiterFactory $agentApiLimiter,
        \App\Service\Social\ReelsPermissions $permissions): JsonResponse
    {
        if (($deny = $this->authorize($request, $agentApiLimiter)) !== null) {
            return $deny;
        }
        $ok = $permissions->saveResult($request->toArray());

        return $this->json(['ok' => $ok], $ok ? 200 : 422);
    }

    #[Route('/brands/reels', name: 'api_brand_reels', methods: ['GET'])]
    public function reels(Request $request, EntityManagerInterface $em, RateLimiterFactory $agentApiLimiter,
        \App\Service\Social\ReelsPermissions $permissions): JsonResponse
    {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }
        $items = [];
        $ids = $em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT c.brand_id FROM reels_consent c JOIN brand_moderation m ON m.brand_id=c.brand_id
             WHERE m.source='self_register' AND m.is_test=0 AND m.status='approved'"
        );
        foreach ($ids as $id) {
            $brand = $em->find(Brand::class, $id);
            if (!$brand?->isPublished() || $brand->isMerged() || $brand->getClosedAt() || !($grant = $permissions->current($brand))) {
                continue;
            }
            $items[] = ['prod_id' => $brand->getId(), 'slug' => $brand->getSlug(), 'title' => $brand->getTitle(),
                'consent_id' => $grant->getId(), 'materials' => $grant->materials];
        }

        return $this->json(['items' => $items], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * ID/slug брендов, опубликованных дрипом (app:brand:publish-tick) за последние N часов —
     * dev не видит, что реально вывел дрип на проде (публикация происходит только тут).
     *
     * hours=0 → все active (полный опубликованный набор, published_at может быть null у легаси).
     */
    #[Route('/brands/published', name: 'api_brands_published', methods: ['GET'])]
    public function publishedRecent(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $hours = (int) $request->query->get('hours', 24);
        if ($hours <= 0) {
            $since = null;
            // Опубликовано = status='active' (853), а не published_at IS NOT NULL (559) —
            // 294 легаси-бренда (сид 11.2025) активны на витрине, но предшествуют дрипу
            // и published_at у них NULL. Полный синк должен видеть весь active-набор.
            $rows = $em->getConnection()->fetchAllAssociative(
                "SELECT id, slug, title, published_at, status, merged_into_id, closed_at FROM brand WHERE status = 'active' ORDER BY published_at DESC, id DESC",
            );
        } else {
            $hours = max(1, min(168, $hours));
            $since = (new \DateTime('now', new \DateTimeZone('Europe/Moscow')))->modify("-{$hours} hours")->format('Y-m-d H:i:s');
            $rows = $em->getConnection()->fetchAllAssociative(
                'SELECT id, slug, title, published_at, status, merged_into_id, closed_at FROM brand WHERE published_at >= ? ORDER BY published_at DESC',
                [$since],
            );
        }

        $selfRegistered = array_flip($em->getConnection()->fetchFirstColumn(
            "SELECT brand_id FROM brand_moderation WHERE source='self_register'"
        ));
        $items = array_map(static fn (array $r) => [
            'slug'         => $r['slug'],
            'title'        => $r['title'],
            'published_at' => $r['published_at'],
            'url'          => 'https://wearbase.ru/ru/brands/' . rawurlencode((string) $r['slug']),
            'prod_id'      => (int) $r['id'],
            'self_register' => isset($selfRegistered[$r['id']]),
            'merged_into_id' => $r['merged_into_id'],
            'closed_at' => $r['closed_at'],
            'status' => $r['status'],
        ], $rows);

        return $this->json(['hours' => $hours, 'since' => $since, 'count' => count($items), 'items' => $items]);
    }

    /**
     * Очередь премодерации самрег-брендов (agent-pull): app:brand:moderate-tick (Mac) читает
     * досье и прогоняет ApplicationMatcher. Токен обязателен (без подписи тела — GET без бизнес-
     * эффекта). Без `?id=` — только заявки `status='queued'` (автопрогон очереди); с явным `?id=`
     * бренд отдаётся независимо от статуса (ручной повторный прогон `--id`, статус не фильтруется) —
     * но только если строка `brand_moderation` для него уже существует, эндпоинт её не заводит.
     */
    #[Route('/moderation/queue', name: 'api_moderation_queue', methods: ['GET'])]
    public function moderationQueue(
        Request $request,
        EntityManagerInterface $em,
        ProductRepository $products,
        RateLimiterFactory $agentApiLimiter,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter, checkSignature: false)) !== null) {
            return $deny;
        }

        $limit = max(1, min(50, (int) $request->query->get('limit', 10)));
        $id    = $request->query->get('id');

        $sql = "SELECT b.id, b.title, b.slug, b.status, b.email, b.phone, b.address, b.city,
                       b.description, b.anons, b.logo, b.founding_year, b.created_at AS registered_at,
                       bm.id AS moderation_id, bm.analyze_attempts, bm.state_hash, bm.source, b.merged_into_id, b.closed_at,
                       (SELECT COUNT(*) FROM brand_link  bl WHERE bl.brand_id = b.id) AS link_count,
                       (SELECT COUNT(*) FROM brand_image bi WHERE bi.brand_id = b.id) AS image_count,
                       (SELECT COUNT(*) FROM product p WHERE p.brand_id = b.id) AS product_count,
                       owner.email AS owner_email, owner.email_verified_at AS owner_email_verified_at
                  FROM brand_moderation bm
                  JOIN brand b ON b.id = bm.brand_id
                  LEFT JOIN brand_user bu ON bu.brand_id = b.id AND bu.role = 'owner'
                  LEFT JOIN client owner ON owner.id = bu.user_id
                 WHERE " . ($id !== null ? 'b.id = ' . (int) $id : "bm.status = 'queued' AND (bm.settle_after IS NULL OR bm.settle_after <= :now)")
            . ' ORDER BY bm.created_at ASC LIMIT ' . $limit;

        $official = $sources = [];
        // Одним запросом для страницы очереди. Общее число ссылок оставляем старым клиентам.
        $rows = $em->getConnection()->fetchAllAssociative($sql, $id !== null ? [] : ['now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $priced = $products->pricedCounts(array_column($rows, 'id'));
        foreach ($em->getRepository(BrandLink::class)->findBy(['brand' => array_column($rows, 'id'), 'status' => Statuses::Active]) as $link) {
            if (ModerationPolicy::officialLink($link->getLinkType(), $link->getLinkUrl())) {
                $official[$link->getBrand()->getId()] = true;
                $sources[$link->getBrand()->getId()][] = $link->getLinkUrl();
            }
        }

        $items = array_map(static fn (array $r): array => [
            'brand_id'             => (int) $r['id'],
            'title'                => $r['title'],
            'slug'                 => $r['slug'],
            'status'               => $r['status'],
            'email'                => $r['email'],
            'phone'                => $r['phone'],
            'address'              => $r['address'],
            'city'                 => $r['city'],
            'description'          => $r['description'],
            'anons'                => $r['anons'],
            'logo'                 => $r['logo'],
            'founding_year'        => $r['founding_year'],
            'registered_at'        => $r['registered_at'],
            'self_register'        => $r['source'] === BrandModeration::SOURCE_SELF_REGISTER,
            'merged_into_id'       => $r['merged_into_id'],
            'closed_at'            => $r['closed_at'],
            'state_hash'           => $r['state_hash'],
            'moderation_id'        => (int) $r['moderation_id'],
            'analyze_attempts'     => (int) $r['analyze_attempts'],
            'link_count'           => (int) $r['link_count'],
            'sources'              => $sources[$r['id']] ?? [],
            'has_official_link'    => isset($official[$r['id']]),
            'image_count'          => (int) $r['image_count'],
            'product_count'        => (int) $r['product_count'],
            'has_priced_product'   => isset($priced[$r['id']]),
            'owner_email'          => $r['owner_email'],
            'owner_email_verified' => $r['owner_email_verified_at'] !== null,
        ], $rows);

        return $this->json(['items' => $items]);
    }

    /**
     * Вердикт агент-конвейера по одному бренду (agent-pull → agent-push): app:brand:moderate-tick
     * прогнал ApplicationMatcher (identity_match/control_proof/evidence) + чек-лист (missing/
     * red_flags), здесь фиксируем в brand_moderation (status=reviewed) и переносим ниша/происхождение
     * на brand, если Mac реально их посчитал (иначе поля отсутствуют — не трогаем). Идемпотентно:
     * повторный вызов перезаписывает анализ, но НЕ дублирует brand_link (owner-provenance не трогаем,
     * см. BrandIngestService::replaceLinks).
     *
     * Тело: {slug, identity_match, control_proof, verdict, evidence, red_flags, missing, summary,
     *        niche_status?, origin_status?, links?:[{link_type, link_url}]}
     */
    #[Route('/moderation/verdict', name: 'api_moderation_verdict', methods: ['POST'])]
    public function moderationVerdict(
        Request $request,
        EntityManagerInterface $em,
        RateLimiterFactory $agentApiLimiter,
        BrandIngestService $ingest,
    ): JsonResponse {
        if (($deny = $this->authorize($request, $agentApiLimiter)) !== null) {
            return $deny;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'invalid json'], Response::HTTP_BAD_REQUEST);
        }

        $slug = trim((string) ($payload['slug'] ?? ''));
        if ($slug === '') {
            return $this->json(['error' => 'slug required'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $brand = $em->getRepository(Brand::class)->findOneBy(['slug' => $slug]);
        if ($brand === null) {
            return $this->json(['status' => 'not_found']);
        }

        return $em->getConnection()->transactional(fn () => $this->saveVerdict($em, $brand, $payload, $ingest));
    }

    private function saveVerdict(EntityManagerInterface $em, Brand $brand, array $payload, BrandIngestService $ingest): JsonResponse
    {
        $moderation = $em->getRepository(BrandModeration::class)->findOneByBrand($brand);
        // Пока агент проверял заявку, прежний slug мог перейти карточке без модерации.
        if (isset($payload['moderation_id']) && $payload['moderation_id'] !== $moderation?->getId()) {
            return $this->json(['status' => 'stale'], Response::HTTP_CONFLICT);
        }
        if ($moderation?->getSource() === BrandModeration::SOURCE_SELF_REGISTER) {
            $em->refresh($moderation, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if ($moderation->getStatus() !== BrandModeration::STATUS_QUEUED
                || $moderation->getStateHash() !== ($payload['state_hash'] ?? null)
                || $moderation->getSettleAfter() > new \DateTimeImmutable() || $brand->isMerged()) {
                return $this->json(['status' => 'stale'], Response::HTTP_CONFLICT);
            }
        }
        if ($moderation === null) {
            // Заявки не было в очереди (напр. ручной прогон мимо самрега) — заводим запись сами.
            $moderation = (new BrandModeration())->setBrand($brand)->setSource(BrandModeration::SOURCE_MANUAL);
            $em->persist($moderation);
        }

        // Старый агент мог считать совпадение домена достаточным до подтверждения почты.
        if (($payload['control_proof'] ?? null) === 'confirmed') {
            $owner = $em->getRepository(BrandUser::class)->findOneBy(['brand' => $brand, 'role' => BrandUser::ROLE_OWNER]);
            if (!$owner?->getUser()?->isEmailVerified()) {
                $payload['control_proof'] = 'unconfirmed';
                $payload['summary'] = str_replace('control=confirmed', 'control=unconfirmed', (string) ($payload['summary'] ?? ''));
            }
        }

        $moderation->setStatus(BrandModeration::STATUS_REVIEWED);
        $moderation->setVerdict(isset($payload['verdict']) ? (string) $payload['verdict'] : null);
        $moderation->setIdentityMatch(isset($payload['identity_match']) ? (string) $payload['identity_match'] : null);
        $moderation->setControlProof(isset($payload['control_proof']) ? (string) $payload['control_proof'] : null);
        $moderation->setEvidence(is_array($payload['evidence'] ?? null) ? $payload['evidence'] : null);
        if ($moderation->getSource() === BrandModeration::SOURCE_SELF_REGISTER) {
            $ingest->stageSuggestions($moderation, is_array($payload['suggestions'] ?? null) ? $payload['suggestions'] : []);
        }
        $moderation->setRedFlags(is_array($payload['red_flags'] ?? null) ? $payload['red_flags'] : null);
        $moderation->setMissing(is_array($payload['missing'] ?? null) ? $payload['missing'] : null);
        $moderation->setSummary(isset($payload['summary']) ? mb_substr((string) $payload['summary'], 0, 4000) : null);
        $moderation->incrementAnalyzeAttempts();
        $moderation->setAnalyzedAt(new \DateTime());

        // Ниша/происхождение — только если Mac реально смог их посчитать (бренд зеркалирован
        // локально); при отсутствии ключей в payload брендовые niche/origin_status не трогаем
        // (см. app:brand:moderate-tick — MVP этого не делает, зеркалирование бренда — этап 2).
        if (in_array($payload['niche_status'] ?? null, ['in', 'off'], true)) {
            $brand->markNiche((string) $payload['niche_status'], 'agent: премодерация самрега', new \DateTime());
        }
        if (in_array($payload['origin_status'] ?? null, ['ru', 'foreign', 'unknown'], true)) {
            $brand->markOrigin((string) $payload['origin_status'], 'agent: премодерация самрега', new \DateTime());
        }

        // Ссылки — только новые (не перетираем owner-provenance, паттерн BrandIngestService::replaceLinks).
        if (is_array($payload['links'] ?? null)) {
            $existingUrls = array_map(static fn (BrandLink $l) => $l->getLinkUrl(), $brand->getLinks()->toArray());
            foreach (array_slice($payload['links'], 0, 20) as $row) {
                $url = trim((string) ($row['link_url'] ?? ''));
                if ($url === '' || !str_starts_with($url, 'http') || in_array($url, $existingUrls, true)) {
                    continue;
                }
                $type = mb_substr((string) ($row['link_type'] ?? 'other'), 0, 32);
                $link = (new BrandLink())->setBrand($brand)->setLinkUrl(mb_substr($url, 0, 255))->setLinkType($type);
                $link->setTitle($type);
                $link->setSlug(substr(md5($type . $url), 0, 24));
                $link->setStatus(Statuses::Active);
                $em->persist($link);
                $existingUrls[] = $url;
            }
        }

        $em->flush();

        return $this->json([
            'status'           => 'reviewed',
            'brand_id'         => $brand->getId(),
            'analyze_attempts' => $moderation->getAnalyzeAttempts(),
            'telegram_handled' => $moderation->getSource() === BrandModeration::SOURCE_SELF_REGISTER,
        ]);
    }

    /** 401/403/429 либо null (доступ разрешён). Подпись тела — только для POST. */
    private function authorize(Request $request, RateLimiterFactory $limiter, bool $checkSignature = true): ?JsonResponse
    {
        if (!$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return $this->json(['error' => 'rate limited'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        if ($this->apiToken === null || trim($this->apiToken) === '') {
            // API не сконфигурирован — закрыт наглухо (fail-closed).
            return $this->json(['error' => 'api disabled'], Response::HTTP_FORBIDDEN);
        }

        // Основной канал — X-Agent-Token (Authorization срезается веб-серверами без
        // fastcgi_param HTTP_AUTHORIZATION); Bearer оставлен как fallback.
        $token = (string) $request->headers->get('X-Agent-Token', '');
        if ($token === '') {
            $auth = (string) $request->headers->get('Authorization', '');
            $token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
        }
        if ($token === '' || !hash_equals($this->apiToken, $token)) {
            return $this->json(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        if ($checkSignature) {
            $secret = (string) ($this->apiSecret ?? '');
            if ($secret === '') {
                return $this->json(['error' => 'api disabled'], Response::HTTP_FORBIDDEN);
            }
            $expected = hash_hmac('sha256', (string) $request->getContent(), $secret);
            if (!hash_equals($expected, (string) $request->headers->get('X-Signature', ''))) {
                return $this->json(['error' => 'bad signature'], Response::HTTP_UNAUTHORIZED);
            }
        }

        return null;
    }
}
