# Справочник console-команд WEARBASE

Ревизия на 2026-06-24. Всего **42** команды (`src/Command/*.php`).

## Как читать

**Где запускать** (инфра расщеплена — см. CLAUDE.md):
- 🖥 **.43** — локальный LLM-сервер (ollama/Qdrant/SearXNG/trafilatura). Весь RAG-стек.
- ☁️ **prod** — боевой сервер (regru), каталог, публикация. Telegram заблокирован.
- 🍎 **Mac** — машина разработчика. Telegram доступен только отсюда.

**Как часто:**
- ⏰ **cron** — по расписанию (приведено).
- 🔁 **демон/фон** — долгоживущий процесс или фоновый батч по мере наполнения базы.
- 👆 **по запросу** — вручную, когда нужно.
- 1️⃣ **разово** — one-off (миграция/фикс/бэкофилл); после исполнения не нужна.

> ⚠️ Долгие батчи — всегда `--no-debug` (иначе OOM на dev-профайлере Doctrine, см. CLAUDE.md).

---

## ⏰ Что реально в cron (сводка)

| Команда | Расписание | Где | Назначение |
|---|---|---|---|
| `app:brand:publish-tick` | `*/5 * * * *` (тик раз в 5 мин, публикация раз в час) | ☁️ prod | дрип-публикация брендов |
| `app:report:pipeline` | `0 */3 * * *` (раз в 3ч) | 🖥/🍎 | сводка RAG-конвейера в TG |
| `app:report:daily` | `30 9 * * *` (ежедневно) | 🍎 Mac | **утренний дайджест** — одно отправление: «требует внимания» + цифры + секции входящих (см. [«Утренний дайджест»](#-утренний-дайджест)) |
| `app:report:weekly` | `15 9 * * 1` (пн, `--digest`) | 🍎 Mac | недельный блок видимости (GSC+Яндекс+публикации) → во входящие дайджеста |
| `app:advisor:tick` | `20 9 * * *` (`--digest`) | 🍎 Mac | советник: сигналы + идеи → во входящие дайджеста |
| `app:competitor:watch` | `25 9 * * *` (`--digest`) | 🍎 Mac | срез ProVybor → во входящие дайджеста |
| `app:social:evaluate` | `0 9 * * 1` (пн, `--digest`) | 🍎 Mac | метрики рубрик соцсетей → во входящие дайджеста |
| `app:yandex:sync` | `0 7 * * *` (без `--report`) | 🍎 Mac | синк Яндекс.Вебмастера; критичные диагностики алертит сразу, цифры — в дайджесте |
| `app:gsc:sync` | `0 8 * * *` (`--report`) | 🍎 Mac | синк Google Search Console; в TG только алерты |
| `app:seo:attach-distribution` | `40 5 * * *` (ежедневно) | 🍎 Mac | подстраховка: привязка копий статей под площадки (var/seo/**) — основной путь автопривязки — сразу при `app:seo:publish-blog`, см. [seo_publishing_strategy.md](seo_publishing_strategy.md) §6б |
| `app:google:index-ping` | `0 11 * * *` (ежедневно) | 🍎 Mac | пинг Google Indexing API (≤200/день) |
| `app:seo:aio-remediate` | `40 8 * * 1` (пн) | 🍎 Mac | closed-loop ремедиация AIO-утечки: thin→генерация / rich→gap-FAQ (`--apply --limit=10 --digest`; 0 результатов — не шлёт) |
| `app:seo:evaluate-experiments` | `0 10 * * *` (ежедневно) | 🍎 Mac | замер ревизий контента → вердикт/откат (closed-loop) |
| `app:currency:update-rates` | `0 12 * * *` (ежедневно) | ☁️ prod | курсы валют ЦБ РФ |
| `app:subscription:expire` | ежедневно (рекоменд.) | ☁️ prod | истечение подписок |
| `app:brand:enrich-contacts` | `*/10 * * * *` (легаси) | 🖥 .43 | обогащение контактами |
| `app:rag:daemon` | непрерывно (под autoscale) | 🍎 Mac | оркестратор RAG-стадий (net + gpu, шарды) |
| `app:rag:autoscale` | `*/3 * * * *` | 🍎 Mac | супервизор baseline + burst по очередям + health-gate |
| `app:social:plan` / `generate` / `publish-tick` | `6:00` / `*/30` / `0 * * * *` | 🍎 Mac | контент-сетка → наполнение → дрип-публикация (TG/VK) |
| `app:social:wardrobe-reels-daily` | `30 10 * * *` (ежедневно, строка `scheduled_command` из миграции) | 🍎 Mac | Скользящее окно гардеробных рилсов до `--days=60` вперёд, слот 21:00 МСК. Дорендеривает v1 готовых шаблонов (`daily.cjs --render-missing`), собирает все готовые манифесты `public_html/images/social/wardrobe-templates/*/manifest.json` (v1–v4), которых нет среди постов рубрики `wardrobe_reels` (любой статус — повторов нет), раскладывает по свободным дням (`WardrobeReelsRotation`: шаблон tNN не чаще раза в 14 дней, соседние дни — разные сегменты) и ставит пачкой `enqueue-wardrobe-reels --slots`. Дыры заполняются при следующем запуске, когда появятся новые ролики; нет готовых — тихо выходит. `--dry-run`. Публикует паблишер. |
| `app:social:ig-comment-replies` | `*/5 * * * *` (строка `scheduled_command` из миграции, `environment='dev'`) | 🍎 Mac | «Кодовое слово в комментарии → ответ в директ со ссылкой» (ссылки в IG-комментариях не кликабельны, в директе — да). Поллинг: IG-посты за 7 дней с `comment_keyword`/`comment_reply` в `script_json` (манифест гардеробных рилсов их несёт из `wardrobe_reels_templates.json`), читает комментарии, на совпавшее слово (регистр/ё не важны, слово целиком, свои комментарии пропускаются) шлёт Private Reply `POST /{ig-id}/messages {recipient:{comment_id}}`; `{ссылка}` → гардероб с `utm_source=instagram&utm_medium=dm&utm_campaign=<script_key>`. Дедуп — `instagram_comment_reply` (UNIQUE `comment_id`); временные ошибки повторяются ≤3 раз с паузой 15 мин, постоянные (окно 7 дней и т.п.) — нет. `--max-replies=20`, `--dry-run` (только чтение, без отправки и записи). Лимит текста — 1000 байт. |
| `app:social:ingest-clicks` | `30 7 * * *` (ежедневно) | 🍎 Mac | closed-loop: UTM-клики из nginx-логов прода (ssh+zgrep) → `social_post_metric.link_taps`; сбой ssh/zgrep → exit 1 (алерт диспетчера) |
| `app:outreach:warm-refresh` | `30 8 * * 1` (пн) | 🍎 Mac | SALES-LOOP: тёплые лиды (клики из GSC) → драфты письма-оффера 5000₽ + сводка во входящие дайджеста (`--digest`; человек-гейт, отправка вручную) |
| `app:seo:gap-report` | `0 8 * * 1` (пн) | 🍎 Mac | автопилот position-листа (`--digest`): дожим 4–10 + gap >10, спрос есть → группы интента + сводка во входящие дайджеста |
| `app:seo:tech-audit` | `30 7 * * 6` (сб) | 🍎 Mac | тех-аудит обходом сайта (`--notify`): чек-лист + битые внутренние ссылки + сироты, в TG только дельта |
| `app:review:pr` | `*/10 * * * *` | 🍎 Mac | авторевью открытых PR локальной моделью: комментарий в PR + пинг в TG (только Mac — там `gh` и ollama) |
| `app:brand:moderate-tick` | `*/30 * * * *` | 🍎 Mac | премодерация саморег-брендов: очередь с прода → ApplicationMatcher → вердикт + TG-досье |
| `app:moderation:timeouts` | `5 9 * * *` | ☁️ prod | таймауты очереди: напоминание про `reviewed` без решения >2д, простой `queued` >48ч, авто-архивация `changes_requested` >14д, зависшие `BrandClaim` >2д |

### 🍎 Mac-крон: одна точка входа + расписание в БД

На Mac больше нет россыпи строк в `crontab`. Вместо неё — **один** тикающий раз в минуту
вызов `app:cron:run-scheduled` (на Mac — строкой `* * * * *` в crontab; launchd-вариант
лежит в `ops/com.wearbase.cron.plist`, но на этой машине не грузится — `$HOME` на внешнем
томе → EIO 5). Команда смотрит таблицу `scheduled_command` и запускает задачи, чьё
cron-время наступило (`CronExpression::isDue`, зона **Europe/Moscow**), пишет трекинг
(last_run/exit/duration/output/next_run) и держит глобальный `flock`, чтобы тики не
наложились. Управление — из админки **/admin → «Крон (расписание)»** (DELETE отключён,
выключение через `enabled`). Тяжёлые RAG-батчи сюда НЕ ставим — их по-прежнему гоняем `nohup`.

⚠️ **Длинный джоб съедает слоты соседей — и слот пропадал навсегда** (разбор 2026-08-01).
Лок глобальный, а джоб запускается синхронно внутри тика: пока он идёт, каждый тик печатает
«Пропуск: предыдущий проход ещё выполняется». `isDue()` совпадает **только в свою минуту**,
поэтому задача, чья минута попала в дыру, не запускалась НИКОГДА — `app:gsc:sync` держал
08:00–09:00, и `app:advisor:snapshot` (50 8 * * *) молчал 13 дней, `app:social:evaluate`
(0 9 * * 1) — с 13 июля, `app:kb:sync-tg` (30 8 * * *) не отработал ни разу. Теперь диспетчер
**догоняет пропущенный слот** по `next_run_at` (у задач без истории `next_run_at IS NULL` —
догонять нечего, они ждут своей минуты). Отсюда два правила: у каждой задачи в кроне должен
быть внутренний бюджет времени заведомо меньше её `timeout_sec`, а диагностика «почему задача
молчит» начинается с `grep 'Пропуск: предыдущий проход' var/log/cron.log`, а не с самой задачи.

**Алерт о падении (с 2026-11-18).** Диспетчер шлёт админу в Telegram (`AdminNotifier`,
`ADMIN_TELEGRAM_CHAT_ID`) сообщение «⚠️ Крон упал» с хвостом вывода, когда задача, работавшая
до этого, вернула ненулевой код, и «✅ Крон снова работает» после починки. Шлёт только на смене
состояния — задача, падающая каждую минуту, не спамит. Повод: `app:kb:sync-tg` падал каждый день
с ~23.09 по 18.11 (крон звал его без `--channel`), и этого никто не видел.

**`app:kb:sync-tg` (30 8 * * *, dev).** Без `--channel` обходит все каналы с `tg: true` в
`config/knowledge/channels.yaml`. Если после простоя первая страница `t.me/s/<канал>` целиком
новее последнего сохранённого поста, сама листает `?before=` назад до стыка (до 20 страниц ≈
400 постов). Новый TG-канал = запись в yaml с `tg: true`, крон трогать не нужно.

**Разделение по окружениям.** У каждой задачи есть поле `environment` (`dev` = Mac, `prod`
= regru, `llm` = .43). Диспетчер на каждой машине читает `CRON_ENV` (`.env`, переопределяется
в `.env.local`; пусто = `dev`) и берёт **только свои** строки. Так одна и та же таблица
обслуживает все три хоста: ставишь крон в общей админке, помечаешь окружением — он
исполнится там, где надо. `.43` сейчас выключен — его строки просто ждут, пока поднимется
его диспетчер.

```bash
php bin/console app:cron:run-scheduled --dry-run   # что due прямо сейчас
# установка агента (из своего Terminal, не из IDE/headless):
cp ops/com.wearbase.cron.plist ~/Library/LaunchAgents/ \
  && launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/com.wearbase.cron.plist
```

Сейчас засеяны три прежних Mac-задачи: `app:gsc:sync`, `app:report:pipeline`, `app:report:daily`.

### 📅 Утренний дайджест

**Правило:** срочное — сразу, информационное — одним сообщением утром.
- **Сразу (как раньше):** алерты диспетчера о падении задач, `app:health:env`, критичные диагностики
  `app:yandex:sync`, алерты `app:gsc:sync --report`, `app:experiment:propose/evaluate`, модерация на проде,
  дрип-публикации прода (`app:brand:publish-tick` сам шлёт «📢 Дрип-публикация» с кнопками).
- **В дайджест:** всё информационное. Команды с флагом `--digest` не шлют в TG, а кладут свою секцию во
  входящие `MorningDigestInbox`: `var/digest/inbox/<Y-m-d МСК>/<order>-<source>.html` (повторный запуск
  того же источника перезаписывает секцию). Старые флаги (`--notify`, без флага) работают как раньше.
- **Сборка:** `app:report:daily` в 09:30 — ядро («🚨 Требует внимания»: задачи Mac-крона с exit≠0 или
  `[WARNING]`/`[ERROR]` в выводе за 26ч + модерация; цифры GSC/Яндекс/публикации/контакты/соцсети без нулевых
  строк; конверсия карточек) + секции по `order`, режет на сообщения ≤4000 знаков по границам секций.
  Сбой любой отправки → exit 1, входящие не помечаются отправленными (алерт диспетчера, секции не теряются).
  По понедельникам недельный блок идёт в том же отправлении.
- **Порядок (`order`):** 10 советник · 20 конкурент · 30 weekly · 40 gap-report · 50 aio-remediate ·
  60 warm-refresh · 70 social:evaluate.
- **Опоздавшие:** если дайджест сегодня уже ушёл (маркер `.sent` в папке дня), `--digest` шлёт секцию
  в TG напрямую — ничего не теряется. Папки старше 7 дней чистятся при отправке.
- **Превью:** `php bin/console app:report:daily --stdout-only --no-debug` — печатает ядро и все секции
  входящих с длиной каждого сообщения; ничего не шлёт и не помечает.

---

## 1. RAG-конвейер (генерация контента брендов)

Поток: `discover → (crawl) → fetch → embed → keywords → generate-content → faq`.
Статус-машина в `brand_rag_pipeline`. Запускаются либо через демон-оркестратор, либо
фоновыми батчами с шардингом. Все — 🖥 **.43**.

| Команда | Зачем | Как часто |
|---|---|---|
| `app:rag:daemon` | Оркестратор: бесконечный цикл, каждая стадия — отдельным дочерним процессом. Базовые наборы: net `discover,crawl,fetch,logo,push` + gpu `embed,generate,enrich,faq,extract` (раздельны → GPU не голодает). `--shard/--total` — параллельные шарды (lock учитывает shard). | 🔁 непрерывно |
| `app:rag:autoscale` | **Супервизор + автоскейл**: держит 1 baseline-net + 1 baseline-gpu (gpu только при живом .119, иначе net-only — не жжём attempts), на заторах поднимает burst-воркеры по глубине очереди (cap по ядрам). health-gate: варнинг, если GPU-очередь копится при мёртвом сервере. Реконсайл = масштаб + респаун. | ⏰ `*/3 * * * *` (Mac) |
| `app:brand:discover` | Этап 0: SearXNG/DB-ссылки → URL-кандидаты в очередь `brand_source_url` (без скачивания). Cap'ы по типу источника. | 🔁 фон (через демон) |
| `app:brand:crawl` | Этап 0.5: для брендов с own_site разворачивает sitemap/ссылки в `own_page` → дренит обычный fetch. Прокси не нужен. | 🔁 фон |
| `app:brand:fetch` | Этап 1: дренит очередь URL → скачивает текст (trafilatura) → `brand_source_document` (кеш 30д, дедуп по content_hash). Финализирует pipeline в `scraped` (**0 корпуса → `dead`**). Мёртвые/недоступные URL → `skipped` (+`http_status` для триажа: 403/404/null). | 🔁 фон (через демон) |
| `app:brand:rediscover` | Сброс брендов с мёртвыми источниками обратно в discover: мусорные URL → `skipped` (soft, остаются для дедупа), pipeline → pre-discover. | 👆 по запросу |
| `app:brand:scrape` | **Легаси-монолит** discover+fetch в одном проходе. Fallback по `--id`. | 👆 по запросу |
| `app:brand:embed` | Этап 2: чанки → эмбеддинги (bge-m3) → Qdrant (`brand_chunks`). Статус → `embedded`. | 🔁 фон (через демон) |
| `app:brand:extract` | Извлечение атрибутов (стили/категории/размеры/гео) + **city и год основания** (→ `brand.city`/`foundingYear`) из корпуса. `--fields-only` — только city/год (backfill без churn атрибутов). | 🔁 фон |
| `app:brand:keywords` | Wordstat-ключевики → `brand_keyword` (заранее, для генерации). **Квота 100/час** — сам встаёт на паузу; НЕ шардить (квота общая). | 🔁 долгий процесс в окне |
| `app:brand:generate-content` | Генерация описания + SEO-meta (RAG-grounded если корпус прошёл gate, иначе legacy). `--grounded-only` → бренд в `deferred` вместо воды. Статус → `done`. | 🔁 фон (GPU-стадия) |
| `app:brand:faq` | SEO: FAQ из Wordstat-фраз, grounded-ответы 27b → `brand_faq` + FAQPage JSON-LD. Без ключевиков → `skipped`. | 🔁 фон |
| `app:brand:wb-enrich` | Ингест товаров с Wildberries в корпус + переэмбедд + регенерация grounded-описания. | 👆 по запросу |
| `app:brand:ask` | **Диагностика**: задать вопрос про бренд через RAG (Qdrant+LLM). Проверить, что в корпусе. | 👆 по запросу |
| `app:brand:pipeline:reset-phantoms` | **Ремонт**: сброс фантомных pipeline-статусов (прогресс заявлен, документов нет). Dry-run по умолчанию. | 👆 по запросу |
| `app:brand:niche-check` | **Ниша-гейт**: классифицирует бренд (мода+красота = `in`, аптека/техника/авто/продукты/гигиена рта/БАД = `off`) фаст-путём по маркерам + локальной LLM → `brand.niche_status`. `off` исключает бренд из всего конвейера (`PipelineQueueRepository`) и дрип-публикации. Недеструктивен; `--set=in\|off\|closed\|reopen\|delete` (с `--id`) — ручное действие/override. Active off-niche только помечает (ручное ревью). Большие батчи: `-d memory_limit=512M … --no-debug`. | ⏰ перед `publish-tick` / 👆 бэкафилл |

> **Порядок cron:** `app:brand:niche-check` должен идти **перед** `app:brand:publish-tick` — гейт пропускает непроверённые (`niche_status IS NULL`), чтобы не стопорить дрип; пометка `off` должна успеть до публикации. Бэкафилл всего каталога — разовым батчем: `php -d memory_limit=512M bin/console app:brand:niche-check 7000 --no-debug`.

---

## 2. Доставка и публикация (dev → prod)

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:brand:push` | Доставка готовых брендов (`isPublishReady`) на прод через `/api/v1/brands/upsert` (HMAC). Приземляются как `new`+`publish_pending`. `--id=N --publish` — приоритетная публикация ручного бренда сразу (минуя дрип, `/api/v1/brands/publish` + IndexNow; `published_at` входит в дневной таргет ramp'а). | 🔁 фон / 👆 ре-пуш с `--force` | 🖥 .43 |
| `app:brand:publish-tick` | Дрип-публикация: ramp-up (5→28/день), окно 9–23 МСК, случайный выбор. Тик раз в 5 мин (диспетчер), но публикация в часе ровно одна — джиттер решает намеченную минуту через `var/publish_tick_state.json`, не блокирующим `sleep` (не держит глобальный крон-лок). Имитирует ручной ввод (анти-SpamBrain). При публикации вплетает бренд в жёсткий граф перелинковки (fail-open). `--now` — публиковать сразу, игнорируя джиттер. | ⏰ `*/5 * * * *` | ☁️ prod |
| `app:brand:build-link-graph` | Жёсткий граф «Похожих брендов» (`brand_related`, 5 исходящих + гарантия ≥2 входящих, нет сирот). Qdrant-эмбеддинги → стили → город → fill. Идемпотентна: существующие рёбра не трогает; `--rebuild` — снести и заново. См. `docs/seo_adoption_plan.md` п.2. | 👆 после массовых публикаций / смены статусов | 🖥 Mac (нужен Qdrant; без него — SQL fallback) |
| `app:linkgraph:orphan-experiment` | HADI-эксперимент с сиротами графа (`apply --plan` / `status` / `end --verdict` / `revert`). ⚠️ Пока эксперимент идёт — не делать `build-link-graph --rebuild`. См. `docs/hadi_orphan_links.md` | 👆 старт / замеры W2–W8 / решение | 🌐 прод |

---

Публикация IG через castbase (по умолчанию выключена, `social_channel.publish_via=local`; кроны не добавлены) —
[marketing_instagram.md §10](marketing_instagram.md): `app:social:handoff` (Mac, раз в 5 мин), `app:social:castbase-sync`
(Mac, раз в минуту), `app:castbase:connect-ig` (разово).

## 3. Контакты брендов

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:wardrobe:ingest-drafts` | Фоновое vision-распознавание приватных batch-drafts с lease/retry. | ⏰ `*/2 * * * *` | ☁️ prod |
| `app:wardrobe:daily-outfits` | Ночной батч «образов на утро»: тянет активный каталог с прода (agent-API `GET /api/v1/wardrobe/daily/catalog`, только гардеробы с согласием на персонализацию), локальной ollama собирает образы на 4 повода (работа/театр/прогулка/встреча) и пушит на прод (`POST .../outfits` — проверяет принадлежность вещей гардеробу, идемпотентно заменяет образы того же дня+повода через soft-delete). Прод не достаёт до домашнего рига — инициирует только Mac. `--wardrobe=ID`, `--dry-run`, `--limit`; `flock var/wardrobe_daily_outfits.lock`. | ⏰ `0 5 * * *` | 🍎 Mac |
| `app:wardrobe:cleanup-drafts` | Через 7 дней очищает photo/`ai_raw` accepted receipts; через 30 дней удаляет abandoned drafts. `--dry-run`. | ⏰ `17 3 * * *` | ☁️ prod |
| `app:native-auth:cleanup` | Удаляет истёкшие refresh receipts, отозванные native device sessions и sessions без действующего refresh. | ⏰ `43 3 * * *` | ☁️ prod |
| `app:wardrobe:ingest-health` | Production gate: scheduler heartbeat 10 мин, oldest pending SLA 15 мин, expired lease, failed/retry и storage. `--json`, `--check`; AI не запускает. Подробнее: [операционная проверка](wardrobe_ingest_operations.md). | ⏰ `*/5 * * * *` + deploy | ☁️ prod |
| `app:family:purchase-reminders` | Только in-app: раз в локальный день напоминает родителям о pending-запросах, а родителям и активированному ребёнку — о delivered-позициях без результата примерки. `--dry-run`, `--now=ISO-8601`; граница дня — Europe/Moscow, дедуп — состояние/объект/дата/получатель. | ⏰ `15 9 * * *` | ☁️ prod |
| `app:notification:deliver-outbox` | Доставляет уже committed email, Telegram и Web Push с lease, retry/backoff и повторной проверкой настроек получателя. | ⏰ `* * * * *` | ☁️ prod |
| `app:notifications:cleanup-web-push` | Удаляет отозванные Web Push subscriptions старше 30 дней. | ⏰ `41 3 * * *` | ☁️ prod |
| `app:contacts:refresh` | Актуализация контактов из RAG-корпуса (новый конвейер, см. `docs/contacts-refresh-plan.md`). TTL-ревалидация, демон-режим. | ⏰/🔁 | 🖥 .43 |
| `app:brand:enrich-contacts` | **Легаси**: разовое обогащение из скрейп-корпуса (27b). Терминальные статусы, HTTP-проверка URL. Вытесняется `contacts:refresh`. | ⏰ `*/10` (пока) | 🖥 .43 |

---

## 4. Outreach (email-активация брендов)

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:outreach:send` | Warmup: activation-письма когорте A (опубликованные бренды с данными), малыми батчами (10→15→25). После warmup — авто-врезка в publish-tick (`OUTREACH_AUTO=1`). | 👆 ручные батчи (warmup) | ☁️ prod |
| `app:outreach:test` | Тест рендера письма на указанный адрес (RuSender REST), без записи в БД. | 👆 по запросу | 👆 |
| `app:outreach:warm-refresh` | **SALES-LOOP** (docs/sales_offer.md): тёплые лиды = active-бренды с реальными кликами/показами из поиска за 28 дней (`gsc_page_stats`, дедуп дублей page_url-вариантов), которым ещё не готовили этот драфт (`outreach_log`). Шаблонные (не LLM) письма-офферы 5000₽ с цифрами трафика + похожими брендами (стиль/город) → `var/outreach/warm-YYYY-MM-DD.md` + сводка в TG (`--digest` — во входящие дайджеста, так в кроне). **Человек-гейт: писем не шлёт**, отправка — ручное решение владельца. | ⏰ `30 8 * * 1` (пн) | 🍎 Mac |

---

## 5. Отчёты и мониторинг

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:report:pipeline` | Сводка RAG-конвейера в TG: парсинг/генерация/ключевики/готовность + темпы за час. | ⏰ `0 */3 * * *` | 🖥/🍎 (TG) |
| `app:report:daily` | Утренний дайджест (см. [«Утренний дайджест»](#-утренний-дайджест)): «требует внимания» + цифры (публикации прода по агент-API, GSC/Яндекс/контакты, РСЯ/соцсети) + секции входящих от `--digest`-команд. `--stdout-only` — превью без отправки. | ⏰ `30 9 * * *` | 🍎 Mac |
| `app:report:weekly` | Недельный дайджест видимости в поиске (неделя-к-неделе): GSC (индекс/показы/клики/позиция), Яндекс (в поиске + топ-500 фраз), публикации прода. Всё из `state_snapshot` (пишет `app:advisor:snapshot`) + `gsc_page_stats`; сравнивает последний снимок с ближайшим к −7д (fallback — самый старый, пока история <7д). `--digest` — во входящие дайджеста, `--stdout-only`. | ⏰ `15 9 * * 1` (пн, `--digest`) | 🍎 Mac |
| `app:seo:gap-report` | Автопилот position-листа (docs/yandex_ai_visibility_monitoring.md) — раньше два ручных SQL по пятницам. `yandex_query_stats` (последний `date_to`) + `gsc_query_stats` (сумма по окну), группировка по интенту тем же `AioQueryClassifier`, что `app:seo:aio-queries`: brand_entity / replace_comparison / geo_category / navigation (совпал title/slug опубликованного бренда) / other. **Две полосы позиций `--band`:** `striking` (3<pos≤10 — первая страница без топ-3, дожать существующий URL) и `gap` (pos>10 — вторая страница); не пересекаются, striking идёт первым. URL-владелец резолвится для ОБОИХ источников: GSC — из `gsc_query_page`, Яндекс — из `yandex_query_page` (см. `app:yandex:sync`). Пишет снапшот `seo_gap_snapshot` (по `source`+`band`+`intent_group`), не мутирует бренды. `--notify` — компактная сводка сразу в TG, `--digest` — та же сводка во входящие утреннего дайджеста (так в кроне). `--source=yandex\|gsc\|both`, `--min-shows`, `--limit`, `--stdout-only`, `--json`. | ⏰ `0 8 * * 1` (пн, до aio-remediate 8:40) | 🍎 Mac |
| `app:seo:tech-audit` | Тех-аудит обходом живого сайта (docs/seo_guide_vasin_gap.md, пробелы 2–3): мета/H1/canonical/alt/дубли title, CTA, оформленный заголовком H1–H4, блок FAQ без JSON-LD `FAQPage`, заглавные/кириллица в URL, битые внутренние ссылки, **страницы-сироты** (в sitemap, но без входящих внутренних ссылок). Обход в две фазы: сначала хабы до исчерпания очереди (`--hub-limit`), потом карточки брендов остатком `--limit`; сироты считаются ТОЛЬКО при исчерпанной фазе хабов, иначе проверка честно пропускается. noindex-страницы (корзина/ЛК/авторизация) из мета-правил исключены. Findings ведутся в `seo_tech_finding` с `fixed_on` (soft-delete, без DELETE) — в TG уходит только **дельта «появилось / исправлено»**. `--base` (по умолчанию `app.site_base_url`), `--link-check-cap`, `--delay-ms`, `--stdout-only`, `--json`. | ⏰ `30 7 * * 6` (сб) | 🍎 Mac |
| `app:seo:wordstat` | Разовый замер спроса: частотность фразы + включающие/похожие запросы (Wordstat, Россия 225), без записи в БД. Пустой ответ = `UNKNOWN`, не «спроса нет». ⚠️ Квота 100/час общая с `app:brand:keywords`. `<phrase> --limit --json`. Инструмент скилла `seo-audit`. | 👆 по запросу | 🖥/🍎 |
| `app:seo:serp` | Живая выдача Яндекса по запросу (Yandex Search API, **платный**, кап `YandexSearchMeter`) + позиция домена: `FOUND` (место + число разных доменов выше — FLAT-группировка занижает) / `NOT_IN_TOP` / `UNKNOWN` (пустой ответ: ключ/кап/4xx — НЕ «не ранжируется»). Регион — дефолт API. `<query> --domain --limit --json`. Инструмент скилла `seo-audit`. ⚠️ На 2026-10-08 ключ мёртв (401), ключ Wordstat на web search даёт 403 — нужна роль `search-api.webSearch.user`. | 👆 по запросу | 🖥/🍎 |
| `app:brand:stats` | Статистика по брендам (консоль). | 👆 по запросу | 👆 |
| `app:brand:check-content` | Проверка качества контента (`--type=description\|meta\|all`, `--export` в JSON). | 👆 по запросу | 🖥 |
| `app:advisor:ask` | Вопрос советнику с ретривом из базы знаний (`topic_chunks`, READ-ONLY). `--role=idea\|framing\|case\|seo\|content` сужает ретрив до роли (без опции — `IDEA_ROLES`; `content` — гайды контент-пайплайна рилсов Васина, только явно); `--chunks` — напечатать найденные чанки JSON и выйти (без снимка и LLM, ретрив для агентов): `app:advisor:ask "вопрос" --role=content --chunks`. | 👆 по запросу | 🍎 Mac |

---

## 6. SEO / Google Search Console

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:gsc:sync` | Search Analytics **тремя срезами**: `[page,date]` → `gsc_page_stats`, `[query,date]` → `gsc_query_stats`, `[query,page]` за окно → `gsc_query_page` (URL-владелец запроса для дожима позиций). Срезы НЕ сводимы один в другой: замер 2026-07-28 — сведение query×page в page-агрегат теряет 50.7% показов (GSC при группировке по query отбрасывает данные), а в query-агрегат раздувает показы на каннибализированных запросах. Экономить вызовы не от чего: 1200 QPM на сайт против 3 запросов в сутки. Пагинация `startRow` — чтобы усечение на `rowLimit=25000` не было молчаливым. Плюс URL Inspection (cap 1500/день, приоритет свежим) → `gsc_index_status`. Fail-open. | ⏰ `0 8 * * *` | 🍎 Mac |
| `app:yandex:sync` | RU-аналог `app:gsc:sync`. `search-urls/in-search` → `yandex_index_status`; `search-queries/popular` **с пагинацией** → `yandex_query_stats` (показы/клики/**позиция**; раньше брали жёстко 500 при 2040 в выдаче — видели четверть); `query-analytics/list` (POST) → `yandex_query_page` — единственный у Яндекса разрез «запрос → наш URL» (позиции в нём нет, связка с `yandex_query_stats` по тексту запроса); `summary` + `diagnostics` + `links/internal/broken` → `yandex_site_health` (ИКС, страниц в поиске, исключено, активные проблемы) с алертом в TG на severity FATAL/CRITICAL/ERROR — там же живут **нарушения (МПК)**. ⚠️ «Битые» ссылки Вебмастера пишутся в `seo_tech_finding` (правило `yandex_broken_link`) только после подтверждения HTTP-кодом: замер 2026-07-28 — 74 сообщённых пары, подтверждено 0 (в этот раздел попадает и «недоступное роботу»: `/cart`, `/login` отдают 200, `/account/orders` → 302). `--queries-cap`, `--no-health`, `--urls-only`, `--queries-only`, `--report` (сводка цифр в TG; в кроне не используется — цифры в утреннем дайджесте). Fail-open. | ⏰ `0 7 * * *` | 🍎 Mac |
| `app:seo:aio-queries` | Regex-свип `gsc_query_stats` под AI Overviews (`AioQueryClassifier`): группирует запросы по формату (вопрос/how-to/сравнение/freshness/**brand_entity «чей бренд»**/…) + ожидаемый trigger rate. Только чтение. `--limit`. Полный reference — [aio_remediation.md](aio_remediation.md). | 👆 по запросу | 🍎 Mac |
| `app:seo:aio-remediate` | **Closed-loop ремедиация AIO-утечки** (гибрид): brand_entity-запросы с показами/0 кликов → published-бренд → **thin** (описание<400) генерит через `generate-content` (measured); **rich** — grounded gap-FAQ (не переписывая тело). `--dry-run` дефолт, `--apply`, `--limit`, `--min-impr`, `--notify` / `--digest` (при 0 результатов сводку не шлёт). См. [aio_remediation.md](aio_remediation.md). | ⏰ `40 8 * * 1` (пн) | 🍎 Mac |
| `app:seo:evaluate-experiments` | Closed-loop замер ревизий контента: `measureAfter≤now` → GSC+Яндекс «после» vs «до» → вердикт win/loss/neutral → **rollback при loss** (`BrandContentVersioner`). Первичный сигнал — Яндекс. | ⏰ `0 10 * * *` | 🍎 Mac |
| `app:gsc:auth` | **Разовый** OAuth (refresh_token) вместо запрещённого SA-ключа. | 1️⃣ при настройке | 🖥 |
| `app:google:index-ping` | Google Indexing API: пинг карточек активных брендов (приоритет свежим, cooldown 14 дней) → `google_index_ping`. Единственный Google-канал (anti-trifecta: Яндекс/Bing — IndexNow). `--limit` (default 180, потолок 200), `--dry-run`. Fail-open: креды `GSC_CREDENTIALS_PATH` только на Mac. ⚠️ **С 2026-07-04 не сработал ни один пинг** (71/71 → 403 `ACCESS_TOKEN_SCOPE_INSUFFICIENT`, проверено 2026-11-23 запросом к `urlNotifications/metadata`): креды — OAuth `authorized_user`, выданы без scope `https://www.googleapis.com/auth/indexing`; refresh-токен scope не расширяет. Лечится переавторизацией OAuth с этим scope (или сервис-аккаунтом-владельцем ресурса в GSC). До 23.11 команда маскировала это под «квота исчерпана» — теперь отказ в доступе = FAILURE. | ⏰ `0 11 * * *` | 🍎 Mac |
| `app:seo:meta-repair` | Ремонт дефектной SEO-meta (пустая / title>60 / desc>155): собирает/тримит по границе слова (`SeoMetaService::fit`), приоритет по показам GSC. `--dry-run`, `--limit`, `--min-impressions`. Чинит только дефектные поля. | 👆 по запросу / периодически | 🍎 .43 (GSC+brand-слой); ☁️ prod для прямой починки live-meta |
| `app:seo:near-dup` | Аудит near-duplicate описаний (Jaccard по word-shingles, DROP≥0.85 / WARN≥0.60). Read-only отчёт, `--threshold`, `--export`. Дубли в генерации уже ловит `NearDuplicateDetector` в generate-content. | 👆 по запросу | 🖥/🍎 |
| `app:seo:listicle` | **SEO Boost / GEO**: статья-рейтинг «ТОП-N в нише» с целевым брендом №1 + реальные конкуренты той же ниши; grounded (описание+RAG), JSON-LD Article+ItemList+FAQPage, quality-gate перед сохранением (бренд не пропущен/отказ/штампы). По умолчанию пишет в `var/seo/`. `<brand_id> [niche]`, `--city` (гео-срез «ТОП {стиль} {город}»), `--top --platform`(vc/dtf/pikabu/press/blog/**dzen**)` --persona --variants --no-faq --force --out`, `--gap-context=<id>` (темы конкурентов из `app:seo:competitor-scan`). Свой аналог КП ContentMagic. Полный reference — [seo_boost.md](seo_boost.md). | 👆 по запросу | 🖥/🍎 (нужна локальная LLM) |
| `app:seo:competitor-scan` | **Разведка конкурентов в выдаче** (Skyscraper, docs/seo_competitor_content.md): по популярным SEO-фразам (`SeoQueryGapProvider` — та же логика, что `app:seo:gap-report`, + опционально `--source=wordstat`) смотрит живую выдачу (`YandexSearchClient`, платный API), классифицирует URL (article/marketplace/social/official_brand_site), скрейпит только article-результаты (30-дневный кэш `competitor_article`), извлекает у них ТОЛЬКО темы/структуру (не факты — юридический риск пересказа) и печатает рекомендованный роут на `app:seo:listicle`/`app:seo:replace-listicle`/`app:seo:guide --gap-context=<seo_competitor_scan id>`. `--source=wordstat\|gsc\|yandex\|both`, `--intent=geo_category,replace_comparison,other`, `--limit`, `--serp-limit`, `--notify`, `--dry-run`. | 👆 по запросу (платный API, в крон не добавлена) | 🖥/🍎 (нужна локальная LLM + Yandex Search API ключ) |
| `app:seo:ranking` | Рейтинги брендов по поисковому спросу (`brand_keyword.monthly_shows`, Wordstat): **бренд→город** + **матрица стиль×город→топ брендов**, CSV+MD в `var/seo/`. Срез в консоль: `--style --city --top`. `--min-kw` режет омоним-хвост. Без LLM. Питает выбор ячеек для листиклов. | 👆 по запросу | 🖥/🍎 |
| `app:seo:publish-blog` | `var/seo/blog/*.md` → `Article` (canonical, MD→HTML, дрип через `publishedAt`). После публикации сам привязывает копии под площадки (см. ниже), `--no-attach-distribution` отключает. `--per-day --start --force --no-judge`. | 👆 по запросу | ☁️ prod (пишет в боевую `article`) |
| `app:seo:republish-blog` | **Переиздание** существующей статьи (приём Т—Ж, вечнозелёный URL): тот же slug, свежие контент/title/`meta_title` (год), `updatedAt=now` (→ dateModified/lastmod/Дзен-фид). `publishedAt`/статус/автор не трогаются. НЕ через `publish-blog --force`. `<slug> [--file --dry-run]`. См. [seo_boost.md](seo_boost.md). | 👆 по запросу (ежегодно на статью) | ☁️ prod (пишет в боевую `article`) |
| `app:seo:attach-distribution` | Привязка готовых копий статьи под площадку (`var/seo/**/*.md`, суффикс `-{platform}(-pN)?.md`) к статьям блога → `article_distribution` (версионируемо, `is_current`). Авто-обнаружение по всему дереву `var/seo` (не по имени папки — копии раскиданы по разным батчам), без аргумента — все найденные площадки разом. Пропускает файлы, чей текст совпадает с блогом (нет персона-дифференциации). `[platform] --dir --dry-run`. | ⏰ `40 5 * * *` (подстраховка) + авто из `publish-blog` | 🍎 Mac |

---

> `GET /rss/dzen.xml` (не консольная команда, публичный роут) — RSS «Дзен для сайтов»:
> отдаёт текущую версию `article_distribution` (platform=dzen), гейт по индексации
> в Яндексе. См. [seo_publishing_strategy.md](seo_publishing_strategy.md) §6/§6а.

## 7. Подписки / биллинг

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:subscription:expire` | Истечение trial/active подписок после end_date (→ past_due/expired) + уведомление владельцам. | ⏰ ежедневно | ☁️ prod |
| `app:subscription:backfill` | Free-trial подписка legacy-брендам с владельцем, но без подписки. Идемпотентно. | 1️⃣ разово/редко | ☁️ prod |

---

## 8. Импорт, обслуживание, one-off

| Команда | Зачем | Как часто | Где |
|---|---|---|---|
| `app:currency:update-rates` | Курсы валют из ЦБ РФ (cbr.ru) / Fixer.io → `exchange_rate`, сброс кеша. | ⏰ `0 12 * * *` | ☁️ prod |
| `app:import:brands` | Импорт брендов с russianstreetwear.club. | 1️⃣ / 👆 | 🖥 |
| `app:import:brand-media` | Импорт изображений и ссылок брендов с russianstreetwear.club. | 1️⃣ / 👆 | 🖥 |
| `app:fetch:lamoda-brands` | Скрейп списка брендов Lamoda → JSON. | 1️⃣ / 👆 | 🖥 |
| `app:brand:fix-slugs` | **Разовый фикс**: транслитерация кириллических слагов (инцидент 06-2026). ⚠️ один алгоритм на dev И проде. | 1️⃣ | 🖥+☁️ |
| `app:migrate-images-to-subdirs` | **Разовая миграция**: плоское хранилище → `ab/cd/` (Vich SubdirNamer). | 1️⃣ | 🖥/☁️ |
| `app:wardrobe:migrate-private-media` | Идемпотентно переносит legacy-фото вещей и AI-черновиков из web-root в `var/uploads`; конфликт содержимого останавливает deploy без удаления исходника. | 🚀 каждый deploy | ☁️ prod |
| `app:seed:test-products` | Тестовые товары для проверки карточки/заказа. | 👆 dev/тест | 🖥 |
| `app:wardrobe:import` | Импорт вещей из ПЛОСКОГО JSON (выгрузка TG-бота, ручной перенос старых записей). Дедуп по `(user, item_no)`. ⚠️ Формат бэкапа `wearbase.wardrobe` НЕ понимает — для него отдельная команда ниже. | 👆 | 🖥/☁️ |
| `app:wardrobe:restore-backup` | Перенос гардероба между инсталляциями из бэкапа `wearbase.wardrobe` v1 (вещи + категории по `code` + галерея). Идемпотентность — `wardrobe_import_map` по тройке (sha256(`--source`), source_user_id, source_item_id): повторный запуск пропускает уже перенесённое и НЕ обновляет карточки. Владельцы только явной картой `--owners-map` (аккаунты не создаются). Один файл, пришедший и как legacy-обложка, и как элемент галереи, схлопывается в одну запись-обложку. Ограничения: `created_at` = дата импорта (сеттера нет), бэкап с историей передач отклоняется целиком (у `transferredAt` тоже нет сеттера — врать про хронологию нельзя). `--photos-dir`, `--renumber-conflicts` (занятый `item_no` выдать заново), `--dry-run`. Физические файлы едут отдельно rsync'ом. | 👆 разовый перенос | 🖥/☁️ |
| `app:review:pr` | Авторевью открытых PR локальной моделью (`gemma4:26b`): дифф через `gh` → находки 🔴/🟠/🟡 комментарием в PR + пинг в TG. Повтор только на новый head-SHA (маркер `local-review:<sha>` в комментарии), `flock var/review_pr.lock` бережёт GPU от переподписки с RAG-демоном. Опции: `--pr=N`, `--dry-run`, `--force`, `--limit`. ⚠️ GitHub Action не подходит — облачный раннер не достаёт до ollama в LAN. | ⏰ `*/10 * * * *` | 🍎 Mac |
| `app:brand:claim-decide` | Решение по заявке на владение брендом (`BrandClaim`) с консоли — точная реплика `BrandClaimAdminController` approve/reject (админ-UI требует логина). `<claimId> approve\|reject [--note=]`. | 👆 по запросу | ☁️ prod |
| `app:brand:merge` | Склейка дубля бренда в выжившую карточку: переносит товары, команду (`brand_user`, дубль связи удаляется), заказы, подписки, юрлица, приглашения, заявки, интент-клики; ставит `merged_into_id` + soft-delete дубля (301 на survivor уже в `BrandsController::show`). SEO/RAG/аналитику не трогает; конфликт slug товара — оставляет на дубле. Идемпотентна. `<duplicateId> <survivorId> [--dry-run]`. | 👆 по запросу | ☁️ prod |

---

## Ревизия — наблюдения

**Дубли / перекрытия:**
1. **`app:brand:scrape` vs `discover`+`fetch`** — scrape это легаси-монолит того же, что делают раздельные этапы 0/1. Используется только как fallback по `--id`. Кандидат на пометку `@deprecated` или удаление, когда демон закроет все кейсы.
2. **`app:brand:enrich-contacts` vs `app:contacts:refresh`** — явно объявлено вытеснение. Держать обе нет смысла после миграции; дать enrich-contacts `@deprecated`-докблок и срок снятия из cron.

**Слабая документированность (нет докблока — для справочника пришлось читать код):**
`app:brand:ask`, `app:brand:stats`, `app:brand:check-content`, `app:brand:generate-content`,
`app:brand:wb-enrich`, `app:import:brands`, `app:import:brand-media`, `app:fetch:lamoda-brands`,
`app:subscription:expire`, `app:seed:test-products`. Стоит добавить хотя бы 2–3 строки «зачем/как часто».

**Несогласованность нейминга:**
- `app:fetch:lamoda-brands` (глагол:объект) против общего паттерна `app:brand:*`. Логичнее `app:import:lamoda-brands` рядом с другими импортами.
- `app:migrate-images-to-subdirs` без namespace-группы (одиночка). Для one-off ок, но стоит вынести в `app:maint:*` или пометить разовость в описании.

**Противоречие по Telegram-инфре (требует проверки):**
`report:daily` утверждает «TG заблокирован с .43 и прода», а `report:pipeline` имеет cron-пример с пути `/home/zyablik/wearbase` (похоже на .43) и шлёт в TG. Уточнить, откуда реально ходит `report:pipeline` — иначе его cron на .43 молча не доставляет.

**One-off без защиты от повторного запуска:**
`fix-slugs` и `migrate-images` идемпотентны (ок). `import:brands`/`import:brand-media`/`fetch:lamoda-brands` — проверить дедуп перед повторным прогоном.

**Не в cron, но критично для наполнения базы:**
RAG-стадии (`discover`/`fetch`/`embed`/`generate-content`/`faq`/`keywords`) живут под `rag:daemon` или ручными батчами. Если демон не supervised (systemd/pm2) — наполнение встаёт молча. Стоит зафиксировать запуск демона как сервис (см. devops).
