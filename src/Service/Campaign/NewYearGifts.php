<?php

declare(strict_types=1);

namespace App\Service\Campaign;

use App\Entity\BrandUser;
use App\Entity\User;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Psr\Clock\ClockInterface;

final readonly class NewYearGifts
{
    public const DAILY_HINTS = 10;

    public function __construct(private ClockInterface $clock, private NewYearTracking $tracking) {}

    public static function isOwner(User $user): bool
    {
        return $user->getBrandUsers()->exists(static fn ($key, BrandUser $member) => self::hasReport($member));
    }

    public static function hasReport(BrandUser $member): bool
    {
        $brand = $member->getBrand();

        return $member->isAcceptedOwner() && !$brand->isMerged() && !$brand->isClosed()
            && !in_array($brand->getStatus(), [Statuses::Deleted, Statuses::System], true);
    }

    public function today(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');
    }

    public function isActive(): bool
    {
        return self::inWindow($this->clock->now());
    }

    public static function inWindow(\DateTimeImmutable $now): bool
    {
        return $now >= new \DateTimeImmutable('2026-12-31 00:00:00 Europe/Moscow')
            && $now < new \DateTimeImmutable('2027-02-01 00:00:00 Europe/Moscow');
    }

    public function greeting(User $user): ?string
    {
        if (!$this->isActive()) {
            return null;
        }
        $this->tracking->recordForUser($user, 'greeting_view');

        return self::isOwner($user) ? 'brand' : 'customer';
    }

    public function dailyBonus(User $user): int
    {
        return str_starts_with($this->today(), '2027-01-') && !self::isOwner($user) ? self::DAILY_HINTS : 0;
    }
}
