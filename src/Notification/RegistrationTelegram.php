<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\Subscription;
use App\Service\BrandActionSigner;
use App\Service\Moderation\ModerationLabels;
use App\Service\Moderation\ModerationPolicy;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RegistrationTelegram
{
    private array $queue = [];

    public function __construct(
        private readonly AdminNotifier $admin,
        private readonly EntityManagerInterface $em,
        private readonly BrandActionSigner $signer,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%env(int:MODERATION_BUTTON_TTL)%')] private readonly int $ttl,
    ) {}

    public function queue(BrandModeration $review): void
    {
        $this->queue[spl_object_id($review)] = $review;
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function flush(): void
    {
        $queue = $this->queue;
        $this->queue = [];
        foreach ($queue as $review) {
            if ($review->getId() && $this->em->isOpen()) {
                $this->sync($review->getId());
            }
        }
    }

    public function sync(int $id): void
    {
        if (!$this->admin->isEnabled()) {
            return;
        }
        $this->em->getConnection()->transactional(function ($db) use ($id): void {
            $review = $this->em->find(BrandModeration::class, $id);
            if (!$review || !$db->fetchOne('SELECT id FROM brand_moderation WHERE id=?', [$id])) {
                return;
            }
            $this->em->refresh($review, LockMode::PESSIMISTIC_WRITE);
            if ($review->getSource() !== BrandModeration::SOURCE_SELF_REGISTER) {
                return;
            }
            $brand = $review->getBrand();
            $owner = $this->em->getRepository(BrandUser::class)->findOneBy(['brand' => $brand, 'role' => BrandUser::ROLE_OWNER])?->getUser();
            $tier = $this->em->getRepository(Subscription::class)->findOneBy(['brand' => $brand], ['id' => 'DESC'])?->getTariff()?->getCode();
            $gaps = ModerationPolicy::forBrand($brand, $review);
            $status = match ($review->getStatus()) {
                'queued' => 'Ожидает проверки', 'reviewed' => 'Ожидает решения',
                'changes_requested' => 'Ждём исправлений', 'approved' => 'Одобрено',
                'rejected' => 'Отклонено', default => 'В архиве',
            };
            $text = implode("\n", array_filter([
                'Самостоятельная регистрация · ' . $brand->getTitle(),
                $owner?->getEmail() . ($owner?->getEmailVerifiedAt() ? ' ✓' : ' · почта не подтверждена'),
                $tier ? 'Тариф ' . $tier : null,
                $status . ($brand->isPublished() ? ' · опубликовано' : ' · не опубликовано'),
                $gaps ? 'Проверить — ' . implode(', ', ModerationLabels::missing($gaps)) : 'Карточка готова к каталогу',
                $review->getAdminNote(),
            ]));
            $buttons = [
                ['text' => 'Открыть карточку', 'url' => $this->urls->generate('admin_brand_edit', ['entityId' => $brand->getId()], UrlGeneratorInterface::ABSOLUTE_URL)],
                ['text' => 'Подготовить ответ', 'url' => $this->urls->generate('admin_brand_intake', ['_fragment' => 'registration-'.$id], UrlGeneratorInterface::ABSOLUTE_URL)],
            ];
            $actions = match ($review->getStatus()) {
                'reviewed' => ['recheck' => 'Повторить проверку', 'approve' => 'Одобрить', 'request-changes' => 'На доработку', 'reject' => 'Отклонить'],
                'changes_requested', 'archived' => ['recheck' => 'Повторить проверку'],
                default => [],
            };
            $exp = time() + $this->ttl;
            $version = $review->actionVersion();
            foreach ($actions as $action => $label) {
                try {
                    $key = $this->signer->sign($action.':'.$version, $brand->getId(), $exp);
                } catch (\LogicException) {
                    break;
                }
                $buttons[] = ['text' => $label, 'url' => $this->urls->generate('brand_moderation_action',
                    ['id' => $brand->getId()] + compact('action', 'exp', 'key', 'version'), UrlGeneratorInterface::ABSOLUTE_URL)];
            }
            $messageId = $this->admin->syncRegistration($review->getTelegramMessageId(), htmlspecialchars($text, ENT_QUOTES), $buttons);
            if (!$review->getTelegramMessageId() && $messageId) {
                $db->update('brand_moderation', ['telegram_message_id' => $messageId], ['id' => $id]);
            }
        });
    }
}
