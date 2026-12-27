<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Brand;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\Notification;
use App\Entity\User;
use App\Notification\NotificationDispatcher;
use App\Repository\BrandUserRepository;
use App\Repository\NotificationRepository;

/**
 * Сообщает владельцу самрег-бренда решение премодерации.
 *
 * До 28.08.2026 решение жило только в БД: BrandModerationController::decide()
 * менял статус и всё — ни письма, ни in-app. Владелец «Русского бренда АХ!»
 * месяц не знал, что от него ждут цену, ИНН и нормальный логотип.
 */
final class ModerationOwnerNotifier
{
    public function __construct(
        private readonly NotificationDispatcher $notifier,
        private readonly BrandUserRepository $brandUsers,
        private readonly NotificationRepository $notifications,
    ) {}

    /** @return array{User,string,string}|null */
    public function reminderAction(BrandModeration $review): ?array
    {
        if (!$review->mayRemindOwner()) {
            return null;
        }
        $brand = $review->getBrand();
        $owners = $this->brandUsers->findBy(['brand' => $brand, 'role' => BrandUser::ROLE_OWNER]);
        if (count($owners) !== 1 || !$owners[0]->isAccepted()) {
            return null;
        }
        $owner = $owners[0]->getUser();
        if (!$owner || $owner->getStatus() !== 'active' || !$owner->getEmail()) {
            return null;
        }
        if (!$owner->isEmailVerified()) {
            return $owner->getEmailVerificationToken() ? [$owner, 'verify', 'Подтвердить почту'] : null;
        }
        $gaps = ModerationPolicy::forBrand($brand, $review);
        foreach (['links' => 'Добавить сайт или соцсеть', 'logo' => 'Загрузить логотип', 'description' => 'Добавить описание'] as $field => $label) {
            if (in_array($field, $gaps, true)) {
                return [$owner, $field, $label];
            }
        }

        return null;
    }

    public function remind(BrandModeration $review, int $hour, bool $dryRun): ?string
    {
        $action = $this->reminderAction($review);
        if (!$action || $review->getOwnerReminderHour() >= $hour) {
            return null;
        }
        [$owner, $field, $label] = $action;
        if (!$dryRun) {
            $brand = $review->getBrand();
            $key = sprintf('onboarding:%d:%d:%s', $review->getId(), $hour, $field);
            $this->notifier->dispatchOnce($owner, Notification::TYPE_SYSTEM, $key, $label.' — '.$brand->getTitle(),
                $label, ['brand_id' => $brand->getId()], 'brand_moderation_result',
                ['brand' => $brand, 'moderation' => $review, 'reminder' => $field, 'label' => $label]);
            $review->setOwnerReminderHour($hour);
        }

        return $label;
    }

    public function published(Brand $brand, string $brandUrl): void
    {
        if (!$brand->isPublished() || !$brand->getPublishedAt() || $brand->isMerged()) {
            return;
        }
        $owners = $this->brandUsers->findBy(['brand' => $brand, 'role' => BrandUser::ROLE_OWNER]);
        if (count($owners) !== 1 || !$owners[0]->isAccepted()) {
            return;
        }
        $this->notifier->dispatchOnce(
            $owners[0]->getUser(), Notification::TYPE_SYSTEM, 'brand_published:'.$brand->getId(),
            sprintf('Бренд «%s» опубликован', $brand->getTitle()),
            'Карточка видна покупателям. Проверьте её в каталоге.',
            ['brand_id' => $brand->getId()], 'brand_published', compact('brand', 'brandUrl'),
        );
    }

    public function notify(Brand $brand, BrandModeration $moderation): void
    {
        $owner = $this->brandUsers->findOneBy(['brand' => $brand, 'role' => BrandUser::ROLE_OWNER])?->getUser();
        if ($owner === null) {
            return; // каталожная карточка без владельца — некому писать
        }

        $title = match ($moderation->getStatus()) {
            BrandModeration::STATUS_APPROVED          => "Бренд «{$brand->getTitle()}» одобрен",
            BrandModeration::STATUS_CHANGES_REQUESTED => "Бренд «{$brand->getTitle()}»: нужно дополнить карточку",
            BrandModeration::STATUS_REJECTED          => "Бренд «{$brand->getTitle()}»: карточка отклонена",
            BrandModeration::STATUS_ARCHIVED          => "Бренд «{$brand->getTitle()}»: заявка отложена",
            default                                   => null,
        };
        if ($title === null) {
            return; // queued/reviewed — решения ещё нет, владельцу писать не о чем
        }

        // Ссылки-кнопки в TG бессрочные, так что повторный клик — обычное дело.
        // У notification и external_notification_outbox уникальный (recipient, dedupe_key),
        // поэтому второй dispatch с тем же ключом уронил бы flush, а вместе с ним
        // и запись решения. Проверяем ключ заранее.
        $dedupeKey = sprintf('moderation:%d:%s', (int) $moderation->getId(), $moderation->getStatus());
        if ($this->notifications->findOneBy(['recipient' => $owner, 'dedupeKey' => $dedupeKey]) !== null) {
            return;
        }

        $this->notifier->dispatch(
            $owner,
            Notification::TYPE_SYSTEM,
            $title,
            $this->body($moderation),
            ['brand_id' => $brand->getId(), 'moderation_id' => $moderation->getId()],
            'brand_moderation_result',
            ['brand' => $brand, 'moderation' => $moderation],
            $dedupeKey,
        );
    }

    private function body(BrandModeration $moderation): string
    {
        return match ($moderation->getStatus()) {
            BrandModeration::STATUS_APPROVED => 'Карточка в очереди. Когда она появится в каталоге, мы пришлём ссылку.',
            BrandModeration::STATUS_REJECTED => $moderation->getAdminNote() ?? 'Карточка отклонена модератором.',
            BrandModeration::STATUS_ARCHIVED => 'Заявку можно вернуть на проверку в любой момент — кнопка «Отправить на повторную проверку» есть в кабинете бренда.',
            default => $moderation->getRequiredMissing()
                ? 'Чтобы опубликовать карточку, дополните её: ' . implode('; ', ModerationLabels::missing($moderation->getRequiredMissing()))
                : 'Проверьте замечания редакции в кабинете бренда и отправьте карточку на повторную проверку.',
        };
    }
}
