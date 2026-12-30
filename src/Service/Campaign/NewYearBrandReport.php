<?php

declare(strict_types=1);

namespace App\Service\Campaign;

use App\Entity\Brand;
use App\Entity\User;
use App\Repository\BrandTrafficRepository;
use App\Repository\BrandUserRepository;
use App\Service\Moderation\ModerationPolicy;

final readonly class NewYearBrandReport
{
    private const FIELD_TIPS = [
        'logo' => 'Загрузите логотип и проверьте, читается ли название на маленьком экране.',
        'description' => 'Расскажите, для кого вы шьёте и чем отличаются ваши вещи. Начните с одного примера из коллекции.',
        'links' => 'Добавьте прямую ссылку на магазин или официальную страницу бренда.',
        'city' => 'Укажите город, чтобы вас могли найти по городскому фильтру.',
        'year' => 'Добавьте год основания. Это поможет покупателям узнать историю марки.',
    ];

    public function __construct(
        private BrandUserRepository $memberships,
        private BrandTrafficRepository $traffic,
    ) {}

    public function forUser(User $user, ?int $brandId): ?array
    {
        $owners = [];
        foreach ($user->getBrandUsers() as $membership) {
            if (NewYearGifts::hasReport($membership)) {
                $owners[$membership->getBrand()->getId()] = $membership;
            }
        }
        $selected = $owners[$brandId ?? array_key_first($owners)] ?? null;
        if (!$selected) {
            return null;
        }

        $brand = $selected->getBrand();
        $traffic = $this->memberships->canManage($selected) ? $this->traffic->recent($brand->getId()) : null;
        $missing = $this->missing($brand);
        $tips = array_values(array_intersect_key(self::FIELD_TIPS, array_flip($missing)));
        $metrics = $traffic['metrics'] ?? [];
        if (empty($metrics['page_view']['value'])) {
            $tips[] = 'Поделитесь ссылкой на опубликованную карточку в соцсетях и через неделю проверьте просмотры.';
        } elseif (($metrics['website']['value'] ?? null) === 0) {
            $tips[] = 'Есть просмотры, но за доступный период нет переходов на сайт. Проверьте ссылку с телефона.';
        }
        $tips[] = 'Вынесите в начало описания бестселлер и укажите его материал и посадку.';
        $tips[] = 'Обновите фотографии коллекции. Покажите вещь в полный рост и детали ткани крупным планом.';
        $tips[] = 'Проверьте, что по ссылке из карточки можно найти актуальные размеры и условия доставки.';

        return [
            'owners' => $owners, 'brand' => $brand, 'traffic' => $traffic,
            'launch' => empty($metrics['page_view']['value']) && empty($metrics['catalog_impression']['value']),
            'filled' => count(self::FIELD_TIPS) - count($missing), 'total' => count(self::FIELD_TIPS),
            'tips' => array_slice($tips, 0, 3),
            // Профиль пока открывает только первую привязку пользователя.
            'canEditHere' => $this->memberships->findOneBy(['user' => $user]) === $selected,
        ];
    }

    private function missing(Brand $brand): array
    {
        $official = $brand->getLinks()->exists(static fn ($key, $link) => $link->isPublished()
            && ModerationPolicy::officialLink($link->getLinkType(), $link->getLinkUrl()));
        $missing = ModerationPolicy::missingFields($brand->getLogo(), $brand->getDescription(), $official);
        if (!trim((string) $brand->getCity())) {
            $missing[] = 'city';
        }
        if (!trim((string) $brand->getFoundingYear())) {
            $missing[] = 'year';
        }

        return $missing;
    }
}
