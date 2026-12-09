# Индекс документации WEARBASE

Каталог всех документов в `docs/`. Точка входа — отсюда. Технический контекст проекта и
конвенции кода — в корневом [`../CLAUDE.md`](../CLAUDE.md).

> Рабочие заметки и ТЗ сторонних проектов переехали сюда из отдельной папки (слияние каталогов документации); вендорный SEO-пакет — в `_seo/` (read-only сторонний тулкит, не править).
> вендорный SEO-пакет — в `_seo/` (read-only сторонний тулкит, не править).

## Маркетинг, позиционирование, SEO

| Документ | О чём |
|---|---|
| [marketing_strategy.md](marketing_strategy.md) | **Стержень бренд-стратегии**: враг (маркетплейс-«арендодатель»), движение «Прямой бренд», мессединг-пиллары, единый роадмап. От 2026-06-16 |
| [marketing_seo.md](marketing_seo.md) | SEO/GEO канал: enemy-кластер «уйти с маркетплейса», on-page рефрейм, GEO/FAQ. Ограничение индексации ~5.3% |
| [marketing_email.md](marketing_email.md) | Email/воронка: двухстадийный ФЗ-38-гейт cold/warm, активационная серия free→paid, newsletter→движение |
| [legal_email_outreach.md](legal_email_outreach.md) | **Комплаенс email-аутрича (РФ, 2026)**: актуальные штрафы с источниками — ФЗ-38 ст.18, КоАП 14.3 ч.4.1 (ФАС, юрлицу 300тыс–1млн₽), 13.11 после реформы 05.2025 (РКН, 300–700тыс, повтор 1,5млн), оборотные за утечки; правило «цена/офер только в warm». От 2026-07-21 |
| [marketing_instagram.md](marketing_instagram.md) | Instagram-контент-план в авто-режиме (drip): рубрики, недельная сетка, конвейер автопубликации, ⚠️ Meta/РФ-рамка |
| [wardrobe_reels.md](wardrobe_reels.md) | **Рилсы цифрового гардероба — основной док + runbook**: шаблонный конвейер (каталог → рендер → daily 10:30 → слот 21:00), гейт ревью `manifest.review.json`, грабли автодорендера, сбои медиа-хоста и перепостановка, текущее расписание. От 2026-10-05, runbook 2026-10-16 |
| [wardrobe_reels_templates.md](wardrobe_reels_templates.md) | Каталог шаблонов рилсов (33, сегменты С1–С6): хук, биты, CTA, кадры, статус ✅/🟡/🔨 — источник `config/social/wardrobe_reels_templates.json` |
| [wardrobe_reels_audiences.md](wardrobe_reels_audiences.md) | Аудитории, боли и рилсы гардероба (сегменты С1–С6). От 2026-10-06 |
| [wardrobe_reels_scenarios.md](wardrobe_reels_scenarios.md) | Сценарии v2 (фото + посыл) — промежуточная версия, заменена шаблонами. От 2026-10-06 |
| [ig_stats_2026-10-07.md](ig_stats_2026-10-07.md) | Статистика @wearbaseru на 07.10 + **протокол сравнения старого и нового формата** (проверка 24.10, решение 31.10) |
| [ig_stats_2026-11-13.md](ig_stats_2026-11-13.md) | Статистика @wearbaseru на 13.11: охват 1582 → 4391 за 30 дн., **итог сравнения форматов** (гардеробные ×3,3 к рилсам брендов), опоздавшие публикации, клики/директ = 0, было → стало |
| [ig_links_options_2026-10.md](ig_links_options_2026-10.md) | Как вести трафик из IG: био, `/ig`, кодовое слово → директ, Stories. Реализовано (#283–#285) |
| [reels_viral_playbook.md](reels_viral_playbook.md) | Плейбук вирусных Reels ниши: 16 разборов, правила с доказательствами, A/B E1–E12. От 2026-07-31 |
| [reels_motion_tools_2026-10-09.md](reels_motion_tools_2026-10-09.md) | Оценка HyperFrames и Remotion (смоук, лицензии): Remotion — пилот озвученных рилсов (PR #298). От 2026-10-09 |
| [reels_reference_neurofam-launch-video_2026-10-09.md](reels_reference_neurofam-launch-video_2026-10-09.md) | Реф neurofam «6 шагов launch-видео» — метод против нашего конвейера. От 2026-10-09 |
| [video_gen_comfyui_reference.md](video_gen_comfyui_reference.md) | Разбор рабочего ComfyUI-сетапа видео-генерации (MiniMax H3 / LTX-2.3 / CosyVoice3 / SeedVR2): промпт-схема `[VISUAL]/[SPEECH]/[SOUNDS]`, чекпойнты, разрешения, замеренная VRAM, экономика Clore. От 2026-08-13 |
| [competitors.md](competitors.md) | Разбор vitrine.market, лид-ген, moat «0% комиссии» |
| [global_analogs.md](global_analogs.md) | На какую зарубежную модель похож WEARBASE (NJAL/Lyst/W&B) + региональные аналоги (Европа/Латам/Азия) + **разбор кейса Musinsa под перенос**; какие фичи перенять по слоям; ключевая дыра — click-трекинг. От 2026-06-23 |
| [competitors_seo_audit.md](competitors_seo_audit.md) | SEO-аудит 6 конкурентов + план захвата трафика по одежде (4 слоя intent, приоритет 1-6). От 2026-06-17 |
| [competitors_global.md](competitors_global.md) | Реестр конкурентов и аналогов по регионам (РФ/Европа/СевАм/Латам/Азия): URL, тип модели, релевантность. От 2026-06-23 |
| [competitors_ru.md](competitors_ru.md) | **Российский ландшафт целиком**: нишевые маркетплейсы (комиссия 30–67%), директории-аналоги (localbrands.pro), концепт-сторы, мейнстрим, рейтинги (РБК Fashion 500). Стратегические зазоры. От 2026-06-23 |
| [competitor_provybor.md](competitor_provybor.md) | **Глубокий разбор ProVybor** — ближайший по модели конкурент (подписка 990 ₽/мес, 0% комиссии): цифры, тарифы, changelog, SEO-дырки, Similarweb-сравнение, чего у нас нет. Срез 2026-08-20 |
| [marketing_reality_check.md](marketing_reality_check.md) | Калибровка допущений стратегии об реальность (БД + рынок + конкуренты): willingness-to-pay, free-каталоги, honest moat. От 2026-06-17 |
| [big_player_roadmap.md](big_player_roadmap.md) | Быть и вести себя как большой игрок: стратегия (быть/вести себя) → роадмап фазами → измеримые действия с KPI. От 2026-06-19 |
| [monetization_economics.md](monetization_economics.md) | Юнит-экономика: себестоимость ≈0, маржа, сколько брендов до MRR, конверсия как связывающее ограничение; услуга 5000₽ vs подписка. От 2026-06-22 |
| [grounded_card_manual_work_price.md](grounded_card_manual_work_price.md) | **Цена ручной работы** под win-win-оффер: измеренный объём на бренд (26 004 симв исходника → 2 880 симв текста + 4 FAQ + 16 атрибутов + 11 ключевиков, медианы по 3479 done) → 3,1–5,0 чел.-часа (1 530–2 490 ₽) против себестоимости ≤4,4 ₽; накоплено 6,2–10,2 чел.-года. Проверка по рынку РФ, разделены измерения и допущения. От 2026-08-05 |
| [sales_offer.md](sales_offer.md) | Оффер «Размещение под ключ» 5000₽ + шаблон холодного письма + плейбук продажи + критерии списка кандидатов (`docs/cold-sales-candidates.csv`) + **§11 плейбук входящего лида с лендинга** (квалификация, развилка бесплатно/5000₽, шаблон ответа). От 2026-06-22, §11 от 2026-07-26 |
| [proof_pack.md](proof_pack.md) | **Proof-pack пути B**: проверенный результат в цифрах (Яндекс показы ×19 425→8135/нед, страниц 339→776 за 7 нед, себестоимость ≈0; GSC 111 кликов/28д, индекс 432/1056) + позиционирование услуги «результат за срок для ICP» (по Райту) + нейминг + кому продавать (fit-тесты) + слабые места пруфа. От 2026-07-19 |
| [seo_adoption_plan.md](seo_adoption_plan.md) | Что берём из пакета `_seo` (CLOSEDLOOP-SEO-FULL + SEO 4.9): GSC, индексация, link-graph, closed-loop |
| [internal_linking_graph_playbook.md](internal_linking_graph_playbook.md) | Граф перелинковки брендов: эффект по GSC/Вебмастеру (не доказан), грабли «богатые богатеют», плейбук переноса + как мерить (holdout) |
| [hadi_orphan_links.md](hadi_orphan_links.md) | HADI-эксперимент `orphans-2026-09`: входящие ссылки сиротам графа vs контроль; правила решения, замеры W2–W8; шаблон HADI-карточки |
| [seo_rules.md](seo_rules.md) | **Канон SEO-правил (v3.0.0)** — единый: WEARBASE-константы + нормативные MUST/SHOULD/NICE + by-design принципы. Свёл в себя бывшие `seo_rules_2.3.0` и `seo_rules_SEO_GUIDE` |
| [seo_tools.md](seo_tools.md) | Справочник SEO-инструментов (коммерческие + open-source, бюджеты) |
| [ahrefs.md](ahrefs.md) | Ahrefs: доступ к проекту, как читать аудит (Error vs Notice), инвентарь проблем + приоритеты, другие инструменты. От 2026-06-22 |
| [directory_playbook_freychu.md](directory_playbook_freychu.md) | Разбор интервью Frey Chu (directory-сайты как бизнес) → переносимые на WEARBASE тактики: enrichment-as-moat, swap-backlink аутрич, reddit/near-me разведка ниш, устойчивость к AIO. Транскрипт залит в RAG `topic_chunks` (канал `freychu`, role=seo, 42 чанка). От 2026-07-21 |
| [getwifi_directory_case.md](getwifi_directory_case.md) | **getwifi.com как эталон директории**: цифры GSC (1903 клика/64k показов, 30% индексации, 6837 «discovered not indexed»), два потолка тонкой директории (индексация + CTR), сверка с RAG (freychu+DrMax), матрица «датум vs конвейер», что делать. + правка балансировки `AdvisorRag::retrieve` по каналам. От 2026-07-21 |
| [agent_readiness.md](agent_readiness.md) | Техническое SEO под AI-агентов (isitagentready.com): robots.txt+Content Signals, llms.txt, Link header, Markdown negotiation, API Catalog. От 2026-06-18 |
| [ai_search_impact.md](ai_search_impact.md) | Влияние майского AI-сдвига Google (AI Mode + Core Update) на WEARBASE: моат grounded-RAG, топ-риски (boilerplate-FAQ/листиклы/индексация), где видео переоценивает риск для одежды; **реализован click-трекинг `/go/{id}`**. От 2026-06-27 |
| [seo_yandex_google_research.md](seo_yandex_google_research.md) | Исследование Яндекс+Google по данным Вебмастера/GSC: спрос ~100% навигационный (по имени бренда), CTR ~0.8% (мы на поз. 9–13), Яндекс индексирует 478 брендов против 81 в Google; быстрые победы + приоритеты. От 2026-07-02 |
| [registration_sources_2026_09.md](registration_sources_2026_09.md) | Откуда пришли регистрации 17–20.09.2026 — атрибуция по access-логам прода, Метрика, дыры в учёте (нет цели «регистрация» в Метрике, источник не пишется в БД). От 2026-09-20 |

## RAG-конвейер, LLM, контент

| Документ | О чём |
|---|---|
| [rag_pipeline.md](rag_pipeline.md) | **Полный reference** RAG-конвейера: discover→fetch→embed→generate, статус-машина, gate качества |
| [rag_pipeline_refactoring.md](rag_pipeline_refactoring.md) | План рефакторинга слоя данных конвейера (SOLID/KISS/DRY): дефекты, нарушения, направления |
| [ad-description-flow.md](ad-description-flow.md) | Флоу генерации рекламного описания бренда |
| [seo_boost.md](seo_boost.md) | **`app:seo:listicle`** + **`app:seo:ranking`**: GEO-листиклы «ТОП-N в нише/городе» (целевой бренд №1) + рейтинги спроса (бренд→город, матрица стиль×город). Grounded, Article+ItemList+FAQPage, quality-gate. Ниша = `BrandStyle`. От 2026-06-24 |
| [trend_zoomer_styles_2026-11.md](trend_zoomer_styles_2026-11.md) | **Что носят зумеры** (рилс @kologrivova_, 17-летние): индислиз (казаки+кожанка+чёрные клёши), Y2K, стритвир, дрип («бренд важнее, хоть палёнка»). Wordstat: индислиз 7.5К + indie sleaze 2.4К, дрип одежда 8К — хабов `indie-sleaze`/`drip` нет, у `y2k` пустое описание. «Ниша» = комплимент. От 2026-11-09 |
| [seo_competitor_content.md](seo_competitor_content.md) | **Разведка конкурентов в выдаче**: SERP по фразе (Yandex Search API) → скрейп статей → извлечение тем/структуры (не фактов — юр. риск) → `--gap-context` в уже существующие `listicle`/`guide`/`replace-listicle` (без нового генератора). Гейт по интенту (`AioQueryClassifier`), 2 новые сущности (`CompetitorArticle`, `SeoCompetitorScan`), anti-duplicate через `NearDuplicateDetector`. Проектирование, реализация не начата. От 2026-09-23 |
| [seo_publishing_platforms.md](seo_publishing_platforms.md) | Полный список площадок для публикации листиклов (20 из КП + Дзен): категории, эффект SEO/GEO, реалистичность автоматизации (API/браузер/ручками), приоритет запуска. От 2026-06-24 |
| [dzen_seo_methodology.md](dzen_seo_methodology.md) | Реверс методологии конкурента (транскрипт видео + разбор реальной Dzen-статьи + КП): анатомия статьи (TOC, ссылки+UTM, CTA, FAQ, Schema, 1300–2000 слов), gap-анализ под `app:seo:listicle`, приоритеты внедрения. От 2026-06-24 |
| [model-ab-bench.md](model-ab-bench.md) | Бенчмарк LLM-моделей генерации (вердикт: gemma4:26b) |
| [airllm.md](airllm.md) | AirLLM (послойный инференс 70B на 4 ГБ VRAM): вердикт — нам не нужна, узкое место диск |
| [drmax_seo_2026_digest.md](drmax_seo_2026_digest.md) | Дайджест канала DrMax SEO (янв–июл 2026): GEO/AI Overviews, GSC-regex, GIST, entity-poisoning, семантический коллапс i18n, линкбилдинг + применение в WEARBASE. Дубль в RAG `topic_chunks` (role=seo). От 2026-07-18 |
| [romarayt_ai_product_models_2026.md](romarayt_ai_product_models_2026.md) | Разбор выборки 542 стартапов YC-2026 (канал `@romarayt`): три модели AI-продукта, критерии продаваемости, 7-дневная проверка идеи, анти-паттерны + чек-лист применения к пути B (продавать контроль, а не генерацию; сузить роль; подписка вместо батчей). Дубль в RAG `topic_chunks` (role=idea). От 2026-08-05 |
| [seo_sitewide_backlog.md](seo_sitewide_backlog.md) | Приоритезированный SEO/GEO-бэклог (страница бренда + site-wide) по grounded-аудиту: тонкие гео-лендинги, GSC-query/Bing Citation Share (измерение), линковка блог↔каталог, robots crawl-бюджет, дубль Organization, свежесть. Только предложения. От 2026-07-19 |
| [aio_remediation.md](aio_remediation.md) | **Closed-loop под AI Overviews**: GSC-query свип (`gsc_query_stats`) → радар AIO-утечки (в дайджест) → `app:seo:aio-remediate` гибрид (thin→генерация/measured, rich→grounded gap-FAQ) → замер/откат `evaluate-experiments`. Классификатор `AioQueryClassifier`, крон, кросс-хост-грабли. От 2026-07-19 |

## Продукт и фичи

| Документ | О чём |
|---|---|
| [mechanic_experiments.md](mechanic_experiments.md) | **Петля экспериментов над механиками**: контур «гипотеза → правка механики → замер → вывод», `app:experiment:propose` (ICE, человек-гейт TG) + `evaluate` (diff-in-diff когорт A/B). От 2026-07-19 |
| [brand_lifecycle.md](brand_lifecycle.md) | **Ниша-гейт + HTTP-семантика бренда**: классификатор `app:brand:niche-check` (мода+красота vs off-niche), гейт конвейера/публикации, 410 для deleted + tombstone для закрывшихся. От 2026-06-24 |
| [international.md](international.md) | Международные рынки: 9 локалей, валюты, SEO непереведённых локалей (noindex) |
| [payments.md](payments.md) | Платежи, провайдеры, юр-слой (оферты/юрлица/возврат предоплаты) |
| [testing.md](testing.md) | Тест-харнес PHPUnit: SQLite var/test.db, автосхема из сущностей, Authenticated*WebTestCase, как писать функциональные тесты |
| [brand_self_service.md](brand_self_service.md) | **Автономное самообслуживание каталога**: триггер = действие клиента (дебаунс через `settle_after`/`state_hash`), статус-машина с таймаутами и дефолтами, таблица авто-решений (разделение «публикуем карточку» ≠ «выдаём права владельца»), матрица владения полями через `BrandDatapoint`, уровни доверия quarantine→verified→trusted, каталог атак + гейты авто-публикации. От 2026-07-30 |
| [brand_verification_options.md](brand_verification_options.md) | **Верификация владения брендом — разведка 2026**: как это делают Trustpilot/GBP/Яндекс Бизнес/2ГИС/WB/Ozon/Ankorstore/NJAL, цены телефонной верификации в РФ (SMS 2.2–11₽ vs голосовой код 0.25₽ vs Telegram Gateway 0.8₽ vs TG-бот 0₽), бесплатные пруфы (скрейп-email, DNS TXT, соцаккаунт, DaData/НПД), почему обязательный backlink = link-spam риск, принятая лестница L0/L1/L2. От 2026-07-30 |
| [brand-claim-verification.md](brand-claim-verification.md) | Методы подтверждения владения брендом |
| [virtual-tryon.md](virtual-tryon.md) | Виртуальная примерочная (VTON) — PoC и запуск в прод |
| [wardrobe_mvp.md](wardrobe_mvp.md) | Цифровой гардероб: совместимый MVP поверх семейных и AI-функций |
| [family_purchase_learning.md](family_purchase_learning.md) | **Семейные покупки и обучаемая носка**: provider-agnostic запрос ребёнка → решение родителя → примерка → фото образа → журнал носок → персональная память; PWA/API/iOS, модель данных, privacy и план. От 2026-08-08 |
| [wardrobe_roadmap.md](wardrobe_roadmap.md) | Семейный гардероб как продуктовая гипотеза/moat: дети, передачи вещей, совместные покупки и AI-стилист |
| [wardrobe_competitors_2026.md](wardrobe_competitors_2026.md) | **Разбор рынка цифровых гардеробов и AI-стилистов + GAP-лист WEARBASE** (2026-08-20): все 11 приложений из рейтинга beautyai по отдельности, РФ-рынок (GetWardrobe уже продаёт семейный гардероб, RU — его крупнейший рынок), люкс-ассистенты, семейно-детский слой; 78 отсутствующих функций в три яруса (table stakes / семья / HNWI), блок «не делать» и фазовый план |
| [wardrobe_hnwi_services.md](wardrobe_hnwi_services.md) | **Гардероб HNWI**: что реально делают консьержи, батлеры и private-client сервисы вокруг одежды — Garde Robe by UOVO, NAP EIP, Farfetch Private Client, страхование и провенанс, дресс-коды; 28 сценариев, которых нет в mass-market closet-приложениях. 42 источника |
| [wardrobe_ai_learning.md](wardrobe_ai_learning.md) | **AI-стилист и обучение**: изоляция личных гардеробов, семейные профили, feedback-loop, embedder/Qdrant, добровольный общий опыт и controlled LoRA. Решение от 2026-08-08 |
| [antifraud_plan.md](antifraud_plan.md) | Антифрод и верификация брендов — план на будущее |
| [superpowers/specs/2026-05-24-product-page-redesign.md](superpowers/specs/2026-05-24-product-page-redesign.md) | Спека редизайна карточки товара (по WB) |
| [superpowers/plans/2026-05-24-product-page-redesign.md](superpowers/plans/2026-05-24-product-page-redesign.md) | План реализации редизайна карточки товара |
| [superpowers/specs/2026-05-31-lead-confirmed-page-design.md](superpowers/specs/2026-05-31-lead-confirmed-page-design.md) | Спека дизайна страницы подтверждённого лида |

## Инфраструктура и эксплуатация

| Документ | О чём |
|---|---|
| [onboarding.md](onboarding.md) | **Локальный запуск с нуля для нового разработчика**: `.env.local.example` → `.env.local`, MySQL (не SQLite), миграции; что LAN-only (LLM-сервер/RAG) и не нужно для разработки. От 2026-07-22 |
| [claude-code-multiple-accounts.md](claude-code-multiple-accounts.md) | Настройка нескольких изолированных аккаунтов Claude Code через `CLAUDE_CONFIG_DIR`: Zsh/Bash, Fish, PowerShell, проверка авторизации и безопасность MCP. От 2026-08-20 |
| [production.md](production.md) | Прод-окружение (reg.ru): env-карта, деплой, известные проблемы |
| [hosting-choice.md](hosting-choice.md) | **Выбор хостинга: уход с reg.ru shared на VPS** — упёрлись в 7 сайтов и 116k/150k inode; сравнение Selectel/Beget/Timeweb Cloud с ценами, санкционный риск Aeza (OFAC, ни tier-1, ни почта туда), рекомендованная схема (Selectel VDS 2-4-50 + FASTPANEL, TG-egress проверять до покупки прокси, Cloudflare Tunnel вместо прокси для домашней LLM), чек-лист миграции (MySQL 9.1 → 8.4 LTS, cron с Mac на VPS) + **почему не переносить tier-1 на зарубежный VPS rustelekom: 152-ФЗ ст.18 ч.5, штраф 1–6 млн ₽**, карта рынка RU-VPS (9 провайдеров) и **план переезда к дедлайну 06.09.2026**. От 2026-08-20 |
| [migration_selectel_2026-11.md](migration_selectel_2026-11.md) | **Переезд reg.ru → Selectel (ноябрь 2026)**: что уже поднято на VDS (wearbase, minerdash, kupon, ii-catalog, forgetborders.club, ugp, mos), скрипты final-sync, TG-туннель на aeza, переключение в два захода (TTL+TXT → A+NS), хвосты (почта, бэкапы, секреты CI). От 2026-11-09 |
| [commands.md](commands.md) | Справочник всех console-команд (зачем/как часто/где + cron) |
| [brand_duplicates.md](brand_duplicates.md) | Дубли брендов: инцидент iseymordc, ранбук `app:brand:merge`, план профилактики в регистрации |
| [llm_infra_handoff.md](llm_infra_handoff.md) | Домашний AI-сервер: snapshot железа, Gemma, vision TBD, embedder, Qdrant и LAN-доступ |
| [v100_nvlink_video_takeaways.md](v100_nvlink_video_takeaways.md) | Выводы из обзора 4× V100 + NVLink vs 2× 3090: доп. карты = контекст, а не скорость; pipeline (llama.cpp/ollama) vs tensor (vLLM) ×2; MoE быстрее плотных; грабли Open WebUI/BF16/квантованного энкодера; что применимо к нашему ригу. 2026-09-24 |
| [llm_relay_handoff.md](llm_relay_handoff.md) | Pull-relay `llmq.php` для локального тестирования вне LAN; production endpoint отдельно |

## Трекеры и история

| Документ | О чём |
|---|---|
| [tasktracker.md](tasktracker.md) | Текущий спринт + бэклог (датированные секции; последняя — маркетинг-роадмап 2026-06-16) |
| [bugtracker.md](bugtracker.md) | Баг-трекер (ЛК, уведомления, тарифы/биллинг) |
| [bugtracker-status.md](bugtracker-status.md) | Статус исправлений по багам |
| [changelog.md](changelog.md) | История релизов |
| [session_friction_audit.md](session_friction_audit.md) | Аудит трения в сессиях Claude Code (19.06–04.07): 10 кластеров + план скиллов/автоматизаций/правок CLAUDE.md |

## Транскрипты и разборы

| Документ | О чём |
|---|---|
| [transcripts/branding-boring-products.md](transcripts/branding-boring-products.md) | Транскрипт видео «как из скучных товаров делают культы» |
| [transcripts/branding-boring-products-theses.md](transcripts/branding-boring-products-theses.md) | Конспект: 8 принципов плейбука + кейсы → база для `marketing_strategy.md` |
| [klyucharev_decisions_2026.md](klyucharev_decisions_2026.md) | Ключарёв (нейроэкономика) «думать долго vs делать быстро» → 5 управленческих ловушек фаундера + коррекции плана (заморозить фронты, WIP=1, необратимое решение — первая продажа). Дубль в RAG `topic_chunks` (role=case). От 2026-07-19 |
| [reels_pipeline_vasinki_adoption.md](reels_pipeline_vasinki_adoption.md) | **Контент-пайплайн Васина (vasinki.ru) → наш конвейер рилсов**: gap-таблица 22 приёмов (есть/берём/план/не берём), план по этапам сценарий→кадры→голос→сборка→QA→публикация, QA-гейт `qa-transcript.cjs`; хэштеги, аватар-липсинк и клон чужого голоса — не берём. От 2026-10-08 |
| [reels_references/whatships_2026-10-09.md](reels_references/whatships_2026-10-09.md) | **Рефы whatships.com + оценка 21st.dev**: каталог launch-видео из X (2 447, вертикальных мало), 15 рефов с хуком/структурой (архив `~/seo-archives/whatships-refs/`), 6 паттернов под наши типы кадров; 21st.dev — только рамки/кинетик-текст/CTA портом в `scene-template.html`, не выдуманный UI, MCP не ставим. От 2026-10-09 |

## Архив (`archive/`)

Устаревшие/консолидированные документы. Сохранены для истории и отката, **не актуальны**.

| Документ | Чем заменён |
|---|---|
| [archive/seo_rules_2.3.0.md](archive/seo_rules_2.3.0.md) | → [seo_rules.md](seo_rules.md) Часть 1 (нормативные правила) |
| [archive/seo_rules_SEO_GUIDE.md](archive/seo_rules_SEO_GUIDE.md) | → [seo_rules.md](seo_rules.md) Часть 0 (WEARBASE-константы) |
