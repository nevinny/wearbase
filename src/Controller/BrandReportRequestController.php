<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Brand;
use App\Repository\BrandUserRepository;
use App\Service\BrandMarketing;
use App\Service\BrandReportInbox;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class BrandReportRequestController extends AbstractController
{
    public function __construct(
        private readonly BrandReportInbox $inbox,
        private readonly BrandUserRepository $members,
    ) {}

    #[Route('/ru/for-brands/report/{slug}', name: 'brand_report_request', defaults: ['_locale' => 'ru'], methods: ['GET', 'POST'])]
    public function __invoke(
        #[MapEntity(mapping: ['slug' => 'slug'])] Brand $brand,
        Request $request,
        RateLimiterFactory $brandReportLimiter,
    ): Response {
        $this->checkBrand($brand);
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
            } elseif (!$brandReportLimiter->create('email-' . hash('sha256', $email))->consume()->isAccepted()) {
                $error = 'Слишком много запросов. Попробуйте через час.';
                $status = 429;
            } elseif ($this->inbox->request($brand, $email, $form->get('placement') === '1', $form->get('marketing') === '1', $form->get('recurring') === '1')) {
                return $this->accepted($brand, $key);
            } else {
                $error = 'Не удалось отправить письмо. Попробуйте ещё раз позже.';
                $status = 503;
            }
        }

        return $this->page($brand, [
            'submitted' => $request->isMethod('GET') && $request->getSession()->getFlashBag()->get($key) !== [],
            'error' => $error,
        ], $status);
    }

    #[Route('/ru/for-brands/report/{slug}/confirm/{token}', name: 'brand_report_confirm',
        requirements: ['token' => '[a-f0-9]{64}'], defaults: ['_locale' => 'ru'], methods: ['GET', 'POST'])]
    public function confirm(
        #[MapEntity(mapping: ['slug' => 'slug'])] Brand $brand,
        string $token,
        Request $request,
    ): Response {
        $this->checkBrand($brand);
        $pending = $this->inbox->pending($brand, $token);
        if (!$pending) {
            return $this->page($brand, ['stage' => 'invalid'], 410);
        }

        $marketing = (bool) $pending['marketing_requested'];
        $recurring = (bool) $pending['recurring_requested'];
        if ($request->isMethod('GET')) {
            return $this->page($brand, ['stage' => 'confirm', 'marketingRequested' => $marketing, 'recurringRequested' => $recurring]);
        }
        if (!$this->isCsrfTokenValid('confirm_report_' . $brand->getId(), (string) $request->request->get('_token'))) {
            return $this->page($brand, [
                'stage' => 'confirm', 'marketingRequested' => $marketing, 'recurringRequested' => $recurring,
                'error' => 'Сессия истекла. Попробуйте ещё раз.',
            ], 403);
        }

        $subscribe = $marketing && $request->request->get('marketing') === '1';
        $result = $this->inbox->confirm((int) $pending['id'], $token, $subscribe, $recurring && $request->request->get('recurring') === '1');
        if (!$result) {
            return $this->page($brand, ['stage' => 'invalid'], 410);
        }

        return $this->page($brand, ['stage' => 'verified'] + $result);
    }

    #[Route('/ru/for-brands/marketing/confirm/{token}', name: 'brand_marketing_confirm',
        requirements: ['token' => '[a-f0-9]{64}'], defaults: ['_locale' => 'ru'], methods: ['GET', 'POST'])]
    public function confirmMarketing(string $token, Request $request, BrandMarketing $marketing): Response
    {
        $consent = $marketing->pendingConsent($token);
        $unsubscribeToken = null;
        if ($consent && $request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('brand_marketing', (string) $request->request->get('_token'))) {
                return $this->privatePage('brand-marketing-confirm', compact('consent', 'unsubscribeToken'))->setStatusCode(403);
            }
            $unsubscribeToken = $marketing->confirm($token);
            $consent = null;
        }

        return $this->privatePage('brand-marketing-confirm', compact('consent', 'unsubscribeToken'))
            ->setStatusCode($consent || $unsubscribeToken ? 200 : 410);
    }

    #[Route('/ru/for-brands/report/recurring/unsubscribe/{token}', name: 'brand_recurring_unsubscribe',
        requirements: ['token' => '[a-f0-9]{64}'], defaults: ['_locale' => 'ru', 'recurring' => true], methods: ['GET', 'POST'])]
    #[Route('/ru/for-brands/report/unsubscribe/{token}', name: 'brand_report_unsubscribe',
        requirements: ['token' => '[a-f0-9]{64}'], defaults: ['_locale' => 'ru'], methods: ['GET', 'POST'])]
    public function unsubscribe(string $token, Request $request, bool $recurring = false): Response
    {
        $done = $request->isMethod('POST');
        if ($done) {
            if (!$this->isCsrfTokenValid('unsubscribe_report', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $revoked = $recurring ? $this->inbox->unsubscribeRecurring($token) : $this->inbox->unsubscribe($token);
            if (!$revoked) {
                throw $this->createNotFoundException();
            }
        }

        return $this->privatePage('brand-report-unsubscribe', compact('done', 'recurring'));
    }

    private function checkBrand(Brand $brand): void
    {
        if ($brand->getStatus() !== Statuses::Active || $brand->isClosed() || $brand->isMerged()
            || $brand->isForeignOrigin() || $brand->getOriginStatus() === 'unknown') {
            throw $this->createNotFoundException();
        }
    }

    private function page(Brand $brand, array $context, int $status = 200): Response
    {
        return $this->privatePage('brand-report-request', $context + [
            'brand' => $brand,
            'marketingConsent' => BrandReportInbox::CONSENT,
            'isMemberOfThisBrand' => $this->getUser() && $this->members->findOneBy(['brand' => $brand, 'user' => $this->getUser()]),
            'error' => null,
        ])->setStatusCode($status);
    }

    private function privatePage(string $name, array $context): Response
    {
        $response = $this->render("tailwind/landing/{$name}.html.twig", $context);
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response->setPrivate()->setCache(['no_store' => true]);
    }

    private function accepted(Brand $brand, string $key): Response
    {
        $this->addFlash($key, true);

        return $this->redirectToRoute('brand_report_request', ['slug' => $brand->getSlug()], 303)
            ->setPrivate()->setCache(['no_store' => true]);
    }
}
