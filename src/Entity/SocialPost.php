<?php

namespace App\Entity;

use App\Repository\SocialPostRepository;
use Doctrine\ORM\Mapping as ORM;
use Nevinny\AdminCoreBundle\Entity\Trait\Created;

/**
 * Единица автопостинга — статус-машина (зеркало BrandRagPipeline):
 * planned → generated → qa_ok → scheduled → publishing → published → done
 * (+ held — на ручной просмотр; generate_failed / publish_failed).
 *
 * Очередь публикации клеймится атомарно (claimPending, FOR UPDATE SKIP LOCKED) по статусу
 * scheduled и подошедшему scheduledAt. См. docs/marketing_instagram.md §4.
 */
#[ORM\Entity(repositoryClass: SocialPostRepository::class)]
#[ORM\Table(name: 'social_post')]
#[ORM\UniqueConstraint(name: 'uniq_channel_consent', columns: ['channel_id', 'reels_consent_id'])]
#[ORM\Index(name: 'idx_sp_status', columns: ['status'])]
#[ORM\Index(name: 'idx_sp_sched', columns: ['status', 'scheduled_at'])]
#[ORM\Index(name: 'idx_sp_channel', columns: ['channel_id'])]
#[ORM\Index(name: 'idx_sp_brand', columns: ['brand_id'])]
class SocialPost
{
    use Created;

    public const STATUS_PLANNED         = 'planned';
    public const STATUS_GENERATED       = 'generated';
    public const STATUS_QA_OK           = 'qa_ok';
    public const STATUS_SCHEDULED       = 'scheduled';
    public const STATUS_PUBLISHING      = 'publishing';
    /** Передан в castbase (publish_via=castbase): публикует он, итог приходит app:social:castbase-sync. */
    public const STATUS_HANDED_OFF      = 'handed_off';
    public const STATUS_PUBLISHED       = 'published';
    public const STATUS_DONE            = 'done';
    /** Требует ручного просмотра: Reels/UGC-рубрики, провал QA, нет медиа. НЕ публикуем автоматически. */
    public const STATUS_HELD            = 'held';
    public const STATUS_GENERATE_FAILED = 'generate_failed';
    public const STATUS_PUBLISH_FAILED  = 'publish_failed';

    public const MEDIA_IMAGE    = 'image';
    public const MEDIA_CAROUSEL = 'carousel';
    public const MEDIA_REELS    = 'reels';
    public const MEDIA_NONE     = 'none';

    /** Ветки A/B: логотип бренда первым слайдом vs последним. */
    public const VARIANT_LOGO_FIRST = 'logo_first';
    public const VARIANT_LOGO_LAST  = 'logo_last';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?SocialChannel $channel = null;

    /** Бренд-герой поста (если рубрика брендовая); null для манифеста/калькулятора. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Brand $brand = null;

    /** Рубрика из контент-плана (calculator|new_drops|manifesto|vs_marketplace|brand_week|...). */
    #[ORM\Column(length: 40, options: ['default' => ''])]
    private string $rubric = '';

    #[ORM\Column(length: 20, options: ['default' => self::STATUS_PLANNED])]
    private string $status = self::STATUS_PLANNED;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $caption = null;

    /** Промпт генерации изображения (адаптивный, из caption через LLM) — храним для разбора/улучшения. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $imagePrompt = null;

    #[ORM\Column(length: 20, options: ['default' => self::MEDIA_NONE])]
    private string $mediaType = self::MEDIA_NONE;

    /**
     * Путь к отрендеренному медиа (картинка/видео). Для карусели — несколько путей,
     * по одному на строку (см. getMediaPaths()/setMediaPaths()).
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $mediaPath = null;

    /**
     * Обложка Reels (cover_url контейнера). Без неё IG берёт первый кадр клипа, а он зависит
     * от ветки A/B — обложка обязана быть одинаковой, иначе эксперимент сравнивает и её.
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $coverPath = null;

    /**
     * Ветка A/B-эксперимента (VARIANT_*), null — пост вне эксперимента.
     * Группировка результатов — app:social:evaluate по (рубрика, вариант).
     */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $variant = null;

    /**
     * Реализованная ступень лестницы хуков + источник битов (SlideScriptComposer), напр.
     * 'f1.rag|c.save'. Пишется только для галерей/Reels (media=carousel|reels) —
     * по нему CaptionGenerator строит первую строку подписи, а app:social:evaluate группирует
     * closed-loop.
     */
    #[ORM\Column(length: 96, nullable: true)]
    private ?string $scriptKey = null;

    /** Сериализованный SlideScript (JSON) — переиспользуется между каруселью и Reels ОДНОГО
     *  бренда (SocialGenerateCommand ищет последний пост бренда с непустым script_json): LLM
     *  недетерминирован, повторный вызов дал бы другой текст. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $scriptJson = null;

    /** Число кадров сценария — нужно app:social:evaluate для watch_ratio Reels. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $slideCount = null;

    /**
     * Фактическая длительность Reels в мс (сумма ReelsSlideshowRenderer::slideSeconds()), NULL
     * для карусели/картинки. P0-2 (§9 №2 плейбука) — watch_ratio делится на неё, а не на оценку
     * задним числом по slide_count: с появлением пер-слайдовой длительности (E1, hook_hold vs
     * flat_150) формула «(slide_count−1)×1500+3000» верна только для flat-профиля.
     */
    #[ORM\Column(nullable: true)]
    private ?int $durationMs = null;

    /** CTA-ссылка (с UTM) — вынесена из подписи, публикаторы оформляют по-своему. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $ctaUrl = null;

    /** Текст-подпись CTA-ссылки (для кликабельного текста в TG). */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $ctaLabel = null;

    /** Сгенерировано ИИ (для обязательной маркировки на площадке). */
    #[ORM\Column(options: ['default' => false])]
    private bool $aiGenerated = false;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $scheduledAt = null;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishedAt = null;

    /** ID опубликованного поста на площадке (для подтягивания метрик). */
    #[ORM\Column(length: 190, nullable: true)]
    private ?string $externalId = null;

    /** Клейм очереди публикации (как brand_source_url.claimed_at). */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $claimedAt = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $priority = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $generateAttempts = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $publishAttempts = 0;

    /** id поста в castbase; NULL у handed_off = POST /v1/posts ещё не удался, handoff повторит с тем же Idempotency-Key. */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $castbasePostId = null;

    /** Поколение передачи в castbase: растёт только при осознанной повторной передаче после завершения прежнего castbase-поста (ключ wb-sp-{id}-g{n}, ref social_post:{id}:g{n}). Не publishAttempts: тот растёт на сетевых повторах. */
    #[ORM\Column(options: ['default' => 0])]
    private int $castbaseGeneration = 0;

    /** Подтверждённый sync'ом итог castbase-поста текущего поколения: published|failed|outcome_unknown; NULL — ещё в работе. Новое поколение передачи допустимо только после failed/outcome_unknown. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $castbaseOutcome = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastError = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannel(): ?SocialChannel
    {
        return $this->channel;
    }

    public function setChannel(?SocialChannel $channel): self
    {
        $this->channel = $channel;
        return $this;
    }

    public function getBrand(): ?Brand
    {
        return $this->brand;
    }

    public function setBrand(?Brand $brand): self
    {
        $this->brand = $brand;
        return $this;
    }

    public function getRubric(): string
    {
        return $this->rubric;
    }

    public function setRubric(string $rubric): self
    {
        $this->rubric = $rubric;
        return $this;
    }

    #[ORM\Column(nullable: true)]
    private ?int $reelsConsentId = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $reelsReview = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $igPublishContainer = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $externalUrl = null;

    public function getIgPublishContainer(): ?string { return $this->igPublishContainer; }
    public function markPublishRequested(string $id): void { $this->igPublishContainer = $id; }
    public function getExternalUrl(): ?string { return $this->externalUrl; }
    public function setExternalUrl(string $url): void { $this->externalUrl = $url; }

    public function getReelsConsentId(): ?int { return $this->reelsConsentId; }
    public function getReelsReview(): ?array { return $this->reelsReview; }

    public function requestReview(int $consentId): void
    {
        $this->reelsConsentId = $consentId;
        $this->scheduledAt = null;
        $this->status = self::STATUS_HELD;
    }

    public function approveReel(string $editor, string $digest): void
    {
        if (!$this->reelsConsentId || $this->status !== self::STATUS_GENERATED || !$this->coverPath || !$this->mediaPath
            || !trim((string) $this->caption) || !trim($editor) || !$digest) {
            throw new \DomainException('Для согласования нужен готовый черновик.');
        }
        $this->reelsReview = ['editor' => $editor, 'at' => date(DATE_ATOM), 'digest' => $digest];
        $this->status = self::STATUS_QA_OK;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        if ($this->reelsConsentId && !$this->reelsReview && in_array($status, [self::STATUS_QA_OK, self::STATUS_SCHEDULED, self::STATUS_PUBLISHING], true)) {
            throw new \DomainException('Не пройдена редакторская проверка Reels.');
        }
        $this->status = $status;
        return $this;
    }

    public function getCaption(): ?string
    {
        return $this->caption;
    }

    public function setCaption(?string $caption): self
    {
        $this->caption = $caption;
        return $this;
    }

    public function getImagePrompt(): ?string
    {
        return $this->imagePrompt;
    }

    public function setImagePrompt(?string $imagePrompt): self
    {
        $this->imagePrompt = $imagePrompt;
        return $this;
    }

    public function getMediaType(): string
    {
        return $this->mediaType;
    }

    public function setMediaType(string $mediaType): self
    {
        $this->mediaType = $mediaType;
        return $this;
    }

    public function getMediaPath(): ?string
    {
        return $this->mediaPath;
    }

    public function setMediaPath(?string $mediaPath): self
    {
        $this->mediaPath = $mediaPath;
        return $this;
    }

    /**
     * Все медиа поста по порядку: одиночная картинка → один элемент, карусель → N слайдов.
     *
     * @return list<string>
     */
    public function getMediaPaths(): array
    {
        if ($this->mediaPath === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode("\n", $this->mediaPath)),
            static fn (string $path) => $path !== '',
        ));
    }

    public function getCoverPath(): ?string
    {
        return $this->coverPath;
    }

    public function setCoverPath(?string $coverPath): self
    {
        $this->coverPath = $coverPath;
        return $this;
    }

    public function getVariant(): ?string
    {
        return $this->variant;
    }

    public function setVariant(?string $variant): self
    {
        $this->variant = $variant;
        return $this;
    }

    public function getScriptKey(): ?string
    {
        return $this->scriptKey;
    }

    public function setScriptKey(?string $scriptKey): self
    {
        $this->scriptKey = $scriptKey;
        return $this;
    }

    public function getScriptJson(): ?string
    {
        return $this->scriptJson;
    }

    public function setScriptJson(?string $scriptJson): self
    {
        $this->scriptJson = $scriptJson;
        return $this;
    }

    /**
     * Кодовое слово «комментарий → ответ в директ» из script_json (ключи comment_keyword / comment_reply
     * манифеста рендера). Отдельных колонок нет: настройка живёт рядом с остальным сценарием поста.
     *
     * @return array{keyword: string, reply: string}|null
     */
    public function commentKeywordConfig(): ?array
    {
        $data = $this->scriptJson === null ? null : json_decode($this->scriptJson, true);
        $keyword = is_array($data) ? ($data['comment_keyword'] ?? null) : null;
        $reply = is_array($data) ? ($data['comment_reply'] ?? null) : null;
        if (!is_string($keyword) || trim($keyword) === '' || !is_string($reply) || trim($reply) === '') {
            return null;
        }

        return ['keyword' => $keyword, 'reply' => $reply];
    }

    public function getSlideCount(): ?int
    {
        return $this->slideCount;
    }

    public function setSlideCount(?int $slideCount): self
    {
        $this->slideCount = $slideCount;
        return $this;
    }

    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    public function setDurationMs(?int $durationMs): self
    {
        $this->durationMs = $durationMs;
        return $this;
    }

    /** @param list<string> $paths слайды карусели по порядку */
    public function setMediaPaths(array $paths): self
    {
        $clean = array_values(array_filter(array_map('trim', $paths), static fn (string $p) => $p !== ''));
        $this->mediaPath = $clean === [] ? null : implode("\n", $clean);

        return $this;
    }

    public function getCtaUrl(): ?string
    {
        return $this->ctaUrl;
    }

    public function setCtaUrl(?string $ctaUrl): self
    {
        $this->ctaUrl = $ctaUrl;
        return $this;
    }

    public function getCtaLabel(): ?string
    {
        return $this->ctaLabel;
    }

    public function setCtaLabel(?string $ctaLabel): self
    {
        $this->ctaLabel = $ctaLabel;
        return $this;
    }

    public function isAiGenerated(): bool
    {
        return $this->aiGenerated;
    }

    public function setAiGenerated(bool $aiGenerated): self
    {
        $this->aiGenerated = $aiGenerated;
        return $this;
    }

    public function getScheduledAt(): ?\DateTimeInterface
    {
        return $this->scheduledAt;
    }

    public function setScheduledAt(?\DateTimeInterface $at): self
    {
        $this->scheduledAt = $at;
        return $this;
    }

    public function getPublishedAt(): ?\DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function setPublishedAt(?\DateTimeInterface $at): self
    {
        $this->publishedAt = $at;
        return $this;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): self
    {
        $this->externalId = $externalId;
        return $this;
    }

    public function getClaimedAt(): ?\DateTimeInterface
    {
        return $this->claimedAt;
    }

    public function setClaimedAt(?\DateTimeInterface $at): self
    {
        $this->claimedAt = $at;
        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): self
    {
        $this->priority = $priority;
        return $this;
    }

    public function getGenerateAttempts(): int
    {
        return $this->generateAttempts;
    }

    public function setGenerateAttempts(int $n): self
    {
        $this->generateAttempts = $n;
        return $this;
    }

    public function getPublishAttempts(): int
    {
        return $this->publishAttempts;
    }

    public function setPublishAttempts(int $n): self
    {
        $this->publishAttempts = $n;
        return $this;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function setLastError(?string $error): self
    {
        $this->lastError = $error;
        return $this;
    }

    public function getCastbasePostId(): ?string
    {
        return $this->castbasePostId;
    }

    public function setCastbasePostId(?string $castbasePostId): self
    {
        $this->castbasePostId = $castbasePostId;
        return $this;
    }

    public function getCastbaseGeneration(): int
    {
        return $this->castbaseGeneration;
    }

    public function setCastbaseGeneration(int $castbaseGeneration): self
    {
        $this->castbaseGeneration = $castbaseGeneration;
        return $this;
    }

    public function getCastbaseOutcome(): ?string
    {
        return $this->castbaseOutcome;
    }

    public function setCastbaseOutcome(?string $castbaseOutcome): self
    {
        $this->castbaseOutcome = $castbaseOutcome;
        return $this;
    }
}
