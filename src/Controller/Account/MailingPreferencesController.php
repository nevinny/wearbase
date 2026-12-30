<?php

declare(strict_types=1);

namespace App\Controller\Account;

use App\Entity\User;
use App\Service\Campaign\NewYearGifts;
use App\Service\Campaign\NewYearTracking;
use App\Service\MailingPreferences;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class MailingPreferencesController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/account/mailing-preferences', name: 'account_mailing_preferences', methods: ['POST'])]
    public function __invoke(Request $request, MailingPreferences $mailing, NewYearGifts $gifts): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $view = $mailing->view($user);
        $action = $request->request->getString('action');
        if (!$view || ($view['state'] === 'blocked' && (!$view['verified'] || $action !== 'unsubscribe'))) {
            throw $this->createAccessDeniedException();
        }

        // Старую форму нельзя применить к другому адресу или виду рассылки.
        $tokenId = implode('_', ['mailing', $user->getId(), $user->getEmail(), $view['segment'], $view['state'], $view['verified']]);
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        if (!in_array($action, ['subscribe', 'unsubscribe'], true)
            || ($action === 'subscribe' && $request->request->getString('consent') !== '1')) {
            return new Response('Выберите действие и подтвердите согласие для подписки.', Response::HTTP_BAD_REQUEST);
        }

        $source = $gifts->isActive() && $view['state'] === 'inactive' ? NewYearTracking::CODE : 'account';
        $result = $mailing->change($user, $action, $source);
        [$type, $message] = match ($result) {
            'active' => ['success', 'Вы подписались на рассылку.'],
            'pending' => ['success', 'Письмо отправлено. Подтвердите подписку по ссылке в нём.'],
            'unsubscribed', 'inactive' => ['success', 'Рассылка отключена.'],
            'limited' => ['error', 'Слишком много запросов. Попробуйте позже.'],
            'blocked' => ['error', 'Рассылка на этот адрес недоступна.'],
            default => ['error', 'Не удалось изменить подписку. Попробуйте позже.'],
        };
        $this->addFlash($type, $message);

        $brand = $request->request->getString('dashboard') === 'brand_dashboard' && $this->isGranted('ROLE_BRAND_MANAGER');

        return $this->redirectToRoute($brand ? 'brand_dashboard' : 'account_dashboard', [], Response::HTTP_SEE_OTHER);
    }
}
