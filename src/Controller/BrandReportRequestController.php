<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Brand;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class BrandReportRequestController extends AbstractController
{
    #[Route('/ru/for-brands/report/{slug}', name: 'brand_report_request', defaults: ['_locale' => 'ru'], methods: ['GET', 'POST'])]
    public function __invoke(
        #[MapEntity(mapping: ['slug' => 'slug'])] Brand $brand,
        Request $request,
        Connection $db,
        RateLimiterFactory $brandReportLimiter,
    ): Response {
        if ($brand->getStatus() !== Statuses::Active || $brand->isClosed() || $brand->isMerged()
            || $brand->isForeignOrigin() || $brand->getOriginStatus() === 'unknown') {
            throw $this->createNotFoundException();
        }

        $key = 'brand_report_' . $brand->getId();
        $error = null;
        $status = 200;
        if ($request->isMethod('POST')) {
            $form = $request->request;
            $email = strtolower(trim((string) $form->get('email', '')));
            if (!$this->isCsrfTokenValid($key, (string) $form->get('_token', ''))) {
                $error = 'Сессия истекла. Обновите страницу и попробуйте ещё раз.';
                $status = 403;
            } elseif (!$brandReportLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
                $error = 'Слишком много запросов. Попробуйте через час.';
                $status = 429;
            } elseif (trim((string) $form->get('company_site', '')) !== '') {
                return $this->accepted($brand, $key);
            } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Укажите корректную рабочую почту.';
                $status = 422;
            } elseif ($form->get('consent') !== '1') {
                $error = 'Для ответа на запрос нужно согласие на обработку персональных данных.';
                $status = 422;
            } else {
                $now = new \DateTimeImmutable();
                $identity = ['brand_id' => $brand->getId(), 'email' => $email, 'request_day' => $now->format('Y-m-d')];
                $placement = $form->get('placement') === '1';
                try {
                    $db->insert('brand_report_request', $identity + [
                        'created_at' => $now->format('Y-m-d H:i:s'),
                        'placement_requested' => (int) $placement,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Повтор за тот же день не отменяет уже запрошенные условия размещения.
                    if ($placement) {
                        $db->update('brand_report_request', ['placement_requested' => 1], $identity);
                    }
                }

                return $this->accepted($brand, $key);
            }
        }

        return $this->render('tailwind/landing/brand-report-request.html.twig', [
            'brand' => $brand,
            'submitted' => $request->isMethod('GET') && $request->getSession()->getFlashBag()->get($key) !== [],
            'error' => $error,
        ])->setStatusCode($status)->setPrivate()->setCache(['no_store' => true]);
    }

    private function accepted(Brand $brand, string $key): Response
    {
        $this->addFlash($key, true);

        return $this->redirectToRoute('brand_report_request', ['slug' => $brand->getSlug()], 303)
            ->setPrivate()->setCache(['no_store' => true]);
    }
}
