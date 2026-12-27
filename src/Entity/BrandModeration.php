<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\BrandModerationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Премодерация самостоятельно зарегистрированного (или заявленного) бренда.
 * Одна строка на бренд (unique brand_id). Заполняется в два прохода:
 *  1. `queued`  — создаётся при регистрации/заявке (RegisterController, этап 2 — BrandClaim).
 *  2. `reviewed` — агент-конвейер (app:brand:moderate-tick, Mac) прогоняет ApplicationMatcher
 *     и пишет вердикт через POST /api/v1/moderation/verdict.
 * Финал — решение администратора по TG-кнопке (BrandModerationController):
 *  approved | changes_requested | rejected.
 */
#[ORM\Entity(repositoryClass: BrandModerationRepository::class)]
class BrandModeration
{
    use BrandIntakeTracking;

    public const SOURCE_SELF_REGISTER = 'self_register';
    public const SOURCE_CLAIM         = 'claim';
    public const SOURCE_MANUAL        = 'manual';

    public const OPTIONAL_FIELDS = ['price', 'founding_year'];
    public const SALES_FLAGS = ['product_without_price'];

    public const STATUS_QUEUED            = 'queued';
    public const STATUS_REVIEWED          = 'reviewed';
    public const STATUS_APPROVED          = 'approved';
    public const STATUS_CHANGES_REQUESTED = 'changes_requested';
    public const STATUS_REJECTED          = 'rejected';
    // Писатель этого статуса (кто и когда архивирует заявку) появится в следующем PR —
    // здесь только заводим значение, чтобы resubmit-гард уже мог на него ссылаться.
    public const STATUS_ARCHIVED          = 'archived';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, unique: true)]
    private ?Brand $brand = null;

    #[ORM\Column(length: 20)]
    private string $source = self::SOURCE_SELF_REGISTER;

    #[ORM\Column(length: 20, options: ['default' => self::STATUS_QUEUED])]
    private string $status = self::STATUS_QUEUED;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $verdict = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $identityMatch = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $controlProof = null;

    /** @var array<int,array{url:string,score:float,matched:array<string,bool>}>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $evidence = null;

    /** @var array<int,string>|null коды красных флагов (+заметка) */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $redFlags = null;

    /** @var array<int,string>|null коды: logo,price,inn,founding_year,production_place,description,links */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $missing = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $analyzeAttempts = 0;

    // type указан явно: DateTimeInterface (интерфейс) не входит в карту типов Doctrine
    // (DefaultTypedFieldMapper знает только DateTime/DateTimeImmutable) — без явного type
    // колонка молча маппится в 'string', а PDO падает при биндинге объекта DateTime.
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $analyzedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $decidedAt = null;

    /** Когда админу последний раз ушло TG-напоминание про эту заявку (app:moderation:timeouts) — троттлинг. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $remindedAt = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $decidedVia = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $adminNote = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstReadyAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstVerifiedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstProductAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstClickAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstVisitAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ownerReturnedAt = null;

    #[ORM\Column]
    private bool $observed = false;

    #[ORM\Column]
    private bool $isTest = false;

    public function startObservation(bool $test = false): void
    {
        $this->observed = true;
        $this->isTest = $test;
    }

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $recheckRequestedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $settleAfter = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $stateHash = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $suggestions = null;

    public function getSuggestions(): array { return $this->suggestions ?? []; }
    public function setSuggestions(array $rows): void { $this->suggestions = $rows; }

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $telegramMessageId = null;

    public function getTelegramMessageId(): ?int { return $this->telegramMessageId; }

    public function actionVersion(): string
    {
        return $this->id . '.' . $this->stateHash . '.' . $this->status;
    }

    // NULL — старые заявки и регистрации без успешного первого письма.
    #[ORM\Column(nullable: true)]
    private ?int $ownerReminderHour = null;

    public function getOwnerReminderHour(): ?int { return $this->ownerReminderHour; }
    public function setOwnerReminderHour(?int $hour): void { $this->ownerReminderHour = $hour; }

    public function mayRemindOwner(): bool
    {
        return $this->ownerReminderHour !== null && $this->source === self::SOURCE_SELF_REGISTER
            && $this->intakeStage !== 'closed' && !$this->brand->isMerged()
            && $this->brand->getStatus() === \Nevinny\AdminCoreBundle\Enum\Statuses::New
            && in_array($this->status, [self::STATUS_QUEUED, self::STATUS_REVIEWED, self::STATUS_CHANGES_REQUESTED], true);
    }

    public function getStateHash(): ?string { return $this->stateHash; }
    public function getSettleAfter(): ?\DateTimeImmutable { return $this->settleAfter; }
    public function getRecheckRequestedAt(): ?\DateTimeImmutable { return $this->recheckRequestedAt; }

    public function requestReview(\DateTimeImmutable $now, \DateTimeImmutable $due): void
    {
        $this->recheckRequestedAt = $now;
        $this->settleAfter = $due;
        $this->stateHash = bin2hex(random_bytes(16));
        $this->status = self::STATUS_QUEUED;
        $this->analyzeAttempts = 0;
        $this->verdict = null;
        $this->missing = $this->redFlags = null;
        $this->decidedAt = $this->remindedAt = null;
    }

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getBrand(): ?Brand { return $this->brand; }
    public function setBrand(?Brand $brand): static { $this->brand = $brand; return $this; }

    public function getSource(): string { return $this->source; }
    public function setSource(string $source): static { $this->source = $source; return $this; }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function getVerdict(): ?string { return $this->verdict; }
    public function setVerdict(?string $verdict): static { $this->verdict = $verdict; return $this; }

    public function getIdentityMatch(): ?string { return $this->identityMatch; }
    public function setIdentityMatch(?string $v): static { $this->identityMatch = $v; return $this; }

    public function getControlProof(): ?string { return $this->controlProof; }
    public function setControlProof(?string $v): static { $this->controlProof = $v; return $this; }

    public function getEvidence(): ?array { return $this->evidence; }
    public function setEvidence(?array $evidence): static { $this->evidence = $evidence; return $this; }

    public function getRedFlags(): ?array { return $this->redFlags; }
    public function setRedFlags(?array $redFlags): static { $this->redFlags = $redFlags; return $this; }

    /** Сохраняем полный результат анализа, но владельцу показываем только обязательные поля. */
    public function getRequiredMissing(): array
    {
        return $this->forOwner($this->missing, self::OPTIONAL_FIELDS);
    }

    public function getCatalogFlags(): array
    {
        return $this->forOwner($this->redFlags, self::SALES_FLAGS);
    }

    private function forOwner(?array $codes, array $optional): array
    {
        return $this->source === self::SOURCE_SELF_REGISTER
            ? array_values(array_diff($codes ?? [], $optional))
            : ($codes ?? []);
    }

    public function getMissing(): ?array { return $this->missing; }
    public function setMissing(?array $missing): static { $this->missing = $missing; return $this; }

    public function getSummary(): ?string { return $this->summary; }
    public function setSummary(?string $summary): static { $this->summary = $summary; return $this; }

    public function getAnalyzeAttempts(): int { return $this->analyzeAttempts; }
    public function setAnalyzeAttempts(int $n): static { $this->analyzeAttempts = $n; return $this; }
    public function incrementAnalyzeAttempts(): static { $this->analyzeAttempts++; return $this; }

    public function getAnalyzedAt(): ?\DateTimeInterface { return $this->analyzedAt; }
    public function setAnalyzedAt(?\DateTimeInterface $at): static { $this->analyzedAt = $at; return $this; }

    public function getDecidedAt(): ?\DateTimeInterface { return $this->decidedAt; }
    public function setDecidedAt(?\DateTimeInterface $at): static { $this->decidedAt = $at; return $this; }

    public function getRemindedAt(): ?\DateTimeInterface { return $this->remindedAt; }
    public function setRemindedAt(?\DateTimeInterface $at): static { $this->remindedAt = $at; return $this; }

    public function getDecidedVia(): ?string { return $this->decidedVia; }
    public function setDecidedVia(?string $via): static { $this->decidedVia = $via; return $this; }

    public function getAdminNote(): ?string { return $this->adminNote; }
    public function setAdminNote(?string $note): static { $this->adminNote = $note; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}
