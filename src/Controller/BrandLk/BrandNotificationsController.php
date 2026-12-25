<?php

declare(strict_types=1);

namespace App\Controller\BrandLk;

use App\Entity\Notification;
use App\Entity\BrandUser;
use App\Service\BrandReportInbox;
use App\Entity\NotificationSettings;
use App\Repository\NotificationRepository;
use App\Repository\NotificationSettingsRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/brand/notifications', name: 'brand_notification')]
class BrandNotificationsController extends BrandDashboardController
{
    private const EVENT_TYPES = [
        Notification::TYPE_ORDER_NEW => 'Новый заказ',
        Notification::TYPE_ORDER_STATUS => 'Статус заказа',
        Notification::TYPE_ORDER_SHIPPED => 'Заказ отправлен',
        Notification::TYPE_ORDER_DELIVERED => 'Заказ доставлен',
        Notification::TYPE_BRAND_INVITE => 'Приглашение в команду',
        Notification::TYPE_PRODUCT_LOW_STOCK => 'Остатки на складе',
        Notification::TYPE_WEEKLY_STATS => 'Еженедельная статистика',
        Notification::TYPE_SYSTEM => 'Системные',
    ];

    /** channelPush в сущности нет (только схема в планах) — добавлять сюда нельзя, setChannelPush() уронит сохранение */
    private const CHANNELS = ['channelEmail', 'channelTelegram', 'channelInapp'];

    #[Route('', name: '')]
    public function index(
        Request $request,
        EntityManagerInterface $em,
        NotificationSettingsRepository $settingsRepo,
        NotificationRepository $notificationRepo,
        BrandReportInbox $inbox,
    ): Response {
        $brand = $this->getActiveBrand();
        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        $member = $em->getRepository(BrandUser::class)->findOneBy(compact('brand', 'user'));
        $eligible = $user->isEmailVerified() && $this->canManageBrand($brand, true);
        if ($request->isMethod('POST') && $request->request->has('publication_reports')) {
            if (!$eligible || !$this->isCsrfTokenValid('publication_reports_'.$brand->getId(), $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $inbox->configurePublication($member, $request->request->getBoolean('first'), $request->request->getBoolean('followup'));
                $this->addFlash('success', 'Настройки отчётов сохранены');
            } catch (\DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }

            return $this->redirectToRoute('brand_notification');
        }

        $existingSettings = $settingsRepo->findByUser($user);
        $indexed = [];
        foreach ($existingSettings as $s) {
            $indexed[$s->getEventType()] = $s;
        }

        if ($request->isMethod('POST')) {
            foreach (self::EVENT_TYPES as $eventType => $label) {
                $settings = $indexed[$eventType] ?? null;
                if ($settings === null) {
                    $settings = new NotificationSettings();
                    $settings->setUser($user);
                    $settings->setEventType($eventType);
                    $em->persist($settings);
                }

                $allSettings = $request->request->all('settings');
                foreach (self::CHANNELS as $channel) {
                    $value = (bool) ($allSettings[$eventType][$channel] ?? false);
                    $setter = 'set' . ucfirst($channel);
                    $settings->$setter($value);
                }
            }
            $em->flush();
            $this->addFlash('success', 'Настройки уведомлений сохранены');
            return $this->redirectToRoute('brand_notification');
        }

        return $this->render('brand_lk/notifications.html.twig', [
            'brand'          => $brand,
            'reports'        => $eligible ? ($inbox->publicationPreferences($member) ?? []) : null,
            'firstDay'       => $inbox->firstDay,
            'followupDay'    => $inbox->followupDay,
            'eventTypes'     => self::EVENT_TYPES,
            'channels'       => self::CHANNELS,
            'settings'       => $indexed,
            'unreadCount'    => $notificationRepo->countUnread($user),
            'notifications'  => $notificationRepo->findForUser($user),
        ]);
    }

    #[Route('/read-all', name: '_read_all', methods: ['POST'])]
    public function readAll(EntityManagerInterface $em): Response
    {
        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        $em->createQuery('UPDATE App\Entity\Notification n SET n.isRead = true WHERE n.user = :user AND n.isRead = false')
            ->setParameter('user', $user)
            ->execute();

        return $this->redirectToRoute('brand_notification');
    }
}
