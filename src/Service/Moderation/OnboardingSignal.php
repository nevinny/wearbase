<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\BrandModeration;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class OnboardingSignal
{
    public function __construct(
        private ClockInterface $clock,
        #[Autowire('%env(int:ONBOARDING_SETTLE_SECONDS)%')] private int $delay,
    ) {}

    public function touch(BrandModeration $review, bool $manual = false): void
    {
        if ($review->getSource() !== BrandModeration::SOURCE_SELF_REGISTER
            || $review->getBrand()?->isMerged()
            || $review->getStatus() === BrandModeration::STATUS_REJECTED
            || (!$manual && $review->getStatus() === BrandModeration::STATUS_ARCHIVED)) {
            return;
        }
        $now = $this->clock->now();
        $review->requestReview($now, $manual ? $now : $now->modify("+$this->delay seconds"));
    }
}
