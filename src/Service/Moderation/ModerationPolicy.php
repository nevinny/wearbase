<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use App\Service\Social\BrandGalleryImages;
use Nevinny\AdminCoreBundle\Enum\Statuses;

final class ModerationPolicy
{
    public const SOCIAL_TYPES = ['instagram', 'vk', 'telegram', 'youtube', 'tiktok'];

    public static function officialLink(?string $type, ?string $url): bool
    {
        return in_array($type, ['website', ...self::SOCIAL_TYPES], true)
            && in_array(strtolower((string) parse_url((string) $url, PHP_URL_SCHEME)), ['https', 'http'], true)
            && (bool) parse_url((string) $url, PHP_URL_HOST)
            && !preg_match('/\s/u', (string) $url);
    }

    public static function missingFields(?string $logo, ?string $description, bool $officialLink): array
    {
        $text = html_entity_decode(strip_tags((string) $description), ENT_QUOTES | ENT_HTML5);

        return array_keys(array_filter([
            'logo' => trim((string) $logo) === '',
            'description' => !preg_match('/\p{L}/u', $text),
            'links' => !$officialLink,
        ]));
    }

    public static function catalogBlockers(?string $identity, ?string $niche, ?string $origin, array $missing, array $flags): array
    {
        $checks = array_keys(array_filter([
            'identity' => $identity !== 'confirmed',
            'niche' => $niche !== 'in',
            'origin' => $origin !== 'ru',
        ]));

        return array_values(array_unique(array_merge(
            $checks, array_diff($missing, BrandModeration::OPTIONAL_FIELDS), array_diff($flags, BrandModeration::SALES_FLAGS),
        )));
    }

    public static function forBrand(Brand $brand, ?BrandModeration $review): array
    {
        $official = $brand->getLinks()->exists(static fn ($key, $link) => $link->isPublished()
            && self::officialLink($link->getLinkType(), $link->getLinkUrl()));
        $missing = self::missingFields($brand->getLogo(), $brand->getDescription(), $official);
        // Эти два сигнала можно пересчитать по текущим полям. Остальные требуют проверки.
        $flags = array_diff($review?->getRedFlags() ?? [], ['no_links', 'empty_card']);

        return self::catalogBlockers(
            $review?->getIdentityMatch(), $brand->getNicheStatus(), $brand->getOriginStatus(), $missing, $flags,
        );
    }

    public static function canPublish(Brand $brand, ?BrandModeration $review): bool
    {
        if (!$brand->isPublishPending() || $brand->getStatus() !== Statuses::New || $brand->isMerged()) {
            return false;
        }

        return $review?->getSource() !== BrandModeration::SOURCE_SELF_REGISTER
            || ($review->getStatus() === BrandModeration::STATUS_APPROVED && $review->getDecidedAt() !== null
                && self::forBrand($brand, $review) === []);
    }

    public static function salesBlockers(?string $authority, bool $priced, bool $sellerReady): array
    {
        return array_keys(array_filter(['authority' => !$authority, 'price' => !$priced, 'seller' => !$sellerReady]));
    }

    public static function promotionBlockers(bool $published, int $usablePhotos, bool $permission): array
    {
        return array_keys(array_filter([
            'publication' => !$published,
            'photos' => $usablePhotos < BrandGalleryImages::MIN_SLIDES,
            'permission' => !$permission,
        ]));
    }
}
