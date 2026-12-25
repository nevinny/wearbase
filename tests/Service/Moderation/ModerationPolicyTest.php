<?php

declare(strict_types=1);

namespace App\Tests\Service\Moderation;

use App\Service\Moderation\ModerationPolicy as Policy;
use App\Service\Social\BrandGalleryImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModerationPolicyTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'empty' => [null, null, null, ['logo', 'description', 'links'], [], ['identity', 'niche', 'origin', 'logo', 'description', 'links']];
        yield 'no products' => ['confirmed', 'in', 'ru', ['price', 'founding_year'], [], []];
        yield 'no price' => ['confirmed', 'in', 'ru', ['price'], ['product_without_price'], []];
        yield 'no trace' => ['no_trace', 'in', 'ru', [], [], ['identity']];
        yield 'unclassified' => ['confirmed', 'in', 'unknown', [], [], ['origin']];
        yield 'duplicate' => ['confirmed', 'in', 'ru', [], ['duplicate_candidate:title~x'], ['duplicate_candidate:title~x']];
        yield 'corrected' => ['confirmed', 'in', 'ru', [], [], []];
    }

    #[DataProvider('cases')]
    public function testCatalog(?string $identity, ?string $niche, ?string $origin, array $missing, array $flags, array $expected): void
    {
        self::assertSame($expected, Policy::catalogBlockers($identity, $niche, $origin, $missing, $flags));
    }

    public function testFields(): void
    {
        self::assertSame(['logo', 'description', 'links'], Policy::missingFields(' ', '<p>&nbsp;...</p>', false));
        self::assertSame([], Policy::missingFields('logo.png', 'Шьём одежду для детей', true));
        self::assertFalse(Policy::officialLink('website', 'javascript:alert(1)'));
        self::assertFalse(Policy::officialLink('marketplace', 'https://example.org/shop'));
        self::assertTrue(Policy::officialLink('vk', 'https://vk.com/shop'));
    }

    public function testIndependentPermissions(): void
    {
        self::assertSame(['authority'], Policy::salesBlockers(null, true, true));
        self::assertSame(['price', 'seller'], Policy::salesBlockers('manual', false, false));
        self::assertSame([], Policy::salesBlockers('manual', true, true));
        self::assertSame(['publication', 'photos'], Policy::promotionBlockers(false, BrandGalleryImages::MIN_SLIDES - 1, true));
        self::assertSame(['permission'], Policy::promotionBlockers(true, BrandGalleryImages::MIN_SLIDES, false));
        self::assertSame([], Policy::promotionBlockers(true, BrandGalleryImages::MIN_SLIDES, true));
    }
}
