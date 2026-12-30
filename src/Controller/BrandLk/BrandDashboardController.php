<?php

declare(strict_types=1);

namespace App\Controller\BrandLk;

use App\Service\Campaign\NewYearGifts;
use App\Service\MailingPreferences;
use App\Entity\BrandModeration;
use App\Entity\Order;
use App\Repository\BrandModerationRepository;
use App\Repository\BrandTrafficRepository;
use App\Service\Moderation\ModerationPolicy;
use App\Service\Social\BrandGalleryImages;
use App\Service\Social\ReelsPermissions;
use App\Entity\Subscription;
use App\Repository\BrandUserRepository;
use App\Repository\OrderRepository;
use App\Repository\ProductIntentClickRepository;
use App\Repository\ProductRepository;
use App\Repository\SellerLegalEntityRepository;
use App\Repository\SubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/brand', name: 'brand_')]
class BrandDashboardController extends AbstractController
{
    public function __construct(
        private readonly BrandUserRepository $brandUserRepository,
        private readonly SubscriptionRepository $subscriptionRepository,
    ) {}

    #[Route('/dashboard', name: 'dashboard')]
    public function dashboard(
        OrderRepository             $orderRepository,
        ProductRepository           $productRepository,
        SellerLegalEntityRepository $legalEntities,
        ProductIntentClickRepository $intentClicks,
        BrandModerationRepository $moderations,
        BrandGalleryImages $gallery,
        ReelsPermissions $permissions,
        BrandTrafficRepository $traffic,
        NewYearGifts $gifts,
        MailingPreferences $mailing,
        \Symfony\Component\HttpFoundation\Request $request,
    ): Response {
        $brand = $this->getActiveBrand();

        $newOrders     = $orderRepository->findBy(['brand' => $brand, 'status' => Order::STATUS_NEW]);
        $recentOrders  = $orderRepository->findBy(['brand' => $brand], ['createdAt' => 'DESC'], 10);
        $lowStockItems = $productRepository->findLowStockVariants($brand);

        // Готовность приёма онлайн-оплаты — тот же предикат, что и в createOrderPayment
        $activeLegalEntity = $legalEntities->findActiveForBrand($brand);
        $paymentReady = $activeLegalEntity?->getReadyPrimaryAccount() !== null;

        $readiness = null;
        $review = $moderations->findOneByBrand($brand);
        if ($review?->getSource() === BrandModeration::SOURCE_SELF_REGISTER) {
            $blockers = ModerationPolicy::forBrand($brand, $review);
            $fields = ['links' => 'Сайт или социальная сеть', 'logo' => 'Логотип', 'description' => 'Описание'];
            $missing = array_intersect_key($fields, array_flip($blockers));
            $priced = $productRepository->pricedCounts([$brand->getId()]);
            $membership = $this->brandUserRepository->findOneBy(['brand' => $brand, 'user' => $this->getUser()]);
            $visitKey = 'owner_visit_'.$brand->getId();
            if ($membership?->isAcceptedOwner() && !$request->getSession()->has($visitKey)) {
                $moderations->recordOwnerVisit($brand, new \DateTimeImmutable());
                $request->getSession()->set($visitKey, true);
            }
            $readiness = [
                'fields' => $fields, 'missing' => $missing, 'next' => array_key_first($missing),
                'needs_email' => $membership?->isAcceptedOwner() && !$membership->getUser()->isEmailVerified(),
                'checks' => array_diff($blockers, array_keys($fields)),
                'sales' => ModerationPolicy::salesBlockers(
                    $membership ? $this->brandUserRepository->ownerAuthority($membership) : null,
                    isset($priced[$brand->getId()]), $paymentReady,
                ),
                'promotion' => $permissions->blockers($brand, count(array_unique($gallery->paths($brand)))),
            ];
        }

        return $this->render('brand_lk/dashboard.html.twig', [
            'newYear' => $gifts->greeting($this->getUser()),
            'mailing' => $mailing->view($this->getUser()),
            'readiness' => $readiness,
            'traffic' => $this->canManageBrand($brand, true) ? $traffic->recent($brand->getId()) : null,
            'brand'              => $brand,
            'new_orders'         => $newOrders,
            'recent_orders'      => $recentOrders,
            'low_stock'          => $lowStockItems,
            'payment_ready'      => $paymentReady,
            'intent_count'       => $paymentReady ? 0 : $intentClicks->countForBrand($brand),
            'subscription'       => $this->getActiveSubscription(),
            'revenue'            => $orderRepository->sumPaidRevenue($brand),
            'orders_total'       => $orderRepository->countByBrand($brand),
            'products_published' => $productRepository->countByBrandAndStatus($brand, 'active'),
        ]);
    }

    /**
     * Возвращает активный бренд текущего пользователя.
     * Если менеджер управляет несколькими брендами — берём первый
     * (впоследствии можно добавить переключатель).
     */
    protected function getActiveBrand(bool $requireOwner = false): \App\Entity\Brand
    {
        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        $brandUser = $this->brandUserRepository->findOneBy(['user' => $user]);

        if ($brandUser === null) {
            throw $this->createAccessDeniedException('Вы не привязаны ни к одному бренду.');
        }
        if ($requireOwner && !$this->brandUserRepository->canManage($brandUser)) {
            throw $this->createAccessDeniedException('Требуются подтверждённые полномочия владельца.');
        }

        return $brandUser->getBrand();
    }

    protected function canManageBrand(\App\Entity\Brand $brand, bool $allowManager = false): bool
    {
        $link = $this->brandUserRepository->findOneBy(['brand' => $brand, 'user' => $this->getUser()]);

        return $this->brandUserRepository->canManage($link, $allowManager);
    }

    protected function getActiveSubscription(): ?Subscription
    {
        return $this->subscriptionRepository->findForCabinet($this->getActiveBrand());
    }
}
