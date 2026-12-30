<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Entity\User;
use App\Notification\AdminNotifier;
use App\Service\MailingPreferences;
use App\Service\BrandClaimService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class EmailVerificationController extends AbstractController
{
    private function dashboard(User $user): Response
    {
        return $this->redirectToRoute($user->isBrandManager() ? 'brand_dashboard' : 'account_dashboard');
    }

    #[Route('/verify-email/resend', name: 'app_resend_verification')]
    public function resend(MailingPreferences $mailing): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        if (!$user) {
            return $this->redirectToRoute('app_login');
        }

        if ($user->isEmailVerified()) {
            $this->addFlash('info', 'Email уже подтверждён');
            return $this->dashboard($user);
        }

        if (!$mailing->resend($user)) {
            $this->addFlash('error', 'Не удалось отправить письмо. Попробуйте позже.');
            return $this->dashboard($user);
        }

        $this->addFlash('success', 'Письмо с подтверждением отправлено повторно');
        return $this->dashboard($user);
    }

    #[Route('/verify-email/{token}', name: 'app_verify_email', methods: ['GET', 'POST'])]
    public function verify(
        string $token,
        Request $request,
        MailingPreferences $mailing,
        EntityManagerInterface $em,
        BrandClaimService $claimService,
        AdminNotifier $adminNotifier,
    ): Response {
        $user = $em->getRepository(User::class)->findOneBy(['emailVerificationToken' => $token]);

        if (!$user) {
            $this->addFlash('error', 'Недействительная ссылка подтверждения');
            return $this->redirectToRoute('app_login');
        }

        $current = $this->getUser();
        if ($current instanceof User && $current->getId() !== $user->getId()) {
            $this->addFlash('error', 'Ссылка для другого аккаунта. Выйдите и откройте её повторно.');
            return $this->dashboard($current);
        }

        if ($user->isEmailVerified()) {
            $this->addFlash('info', 'Email уже подтверждён');
            return $current ? $this->dashboard($user) : $this->redirectToRoute('app_login');
        }

        $consent = $mailing->pendingConsent($user);
        $accept = false;
        if ($consent !== null) {
            $csrfId = 'verify-mailing-'.hash('sha256', $token);
            $choice = $request->request->getString('choice');
            $invalid = $request->isMethod('POST') && (!$this->isCsrfTokenValid($csrfId, $request->request->getString('_token'))
                || !in_array($choice, ['subscribe', 'email'], true));
            if (!$request->isMethod('POST') || $invalid) {
                return $this->render('auth/verify_mailing.html.twig', compact('consent', 'csrfId', 'invalid'), new Response('', $invalid ? 403 : 200, [
                    'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex',
                ]));
            }
            $accept = $choice === 'subscribe';
        }

        $subscribed = $em->wrapInTransaction(static function () use ($user, $mailing, $consent, $accept): bool {
            $subscribed = $consent !== null && $mailing->finish($user, $accept);
            $user->setEmailVerifiedAt(new \DateTimeImmutable());
            $user->setEmailVerificationToken(null);

            return $subscribed;
        });
        $this->addFlash('success', $subscribed ? 'Email и подписка подтверждены!' : 'Email успешно подтверждён!');
        if (!$subscribed && ($accept || $request->request->get('choice') === 'subscribe')) {
            $this->addFlash('info', 'Подписка не включена. Управлять рассылкой можно в кабинете.');
        }

        $granted = $claimService->grantDeferredClaims($user);
        foreach ($granted as $claim) {
            $brandTitle = (string) $claim->getBrand()->getTitle();
            $adminNotifier->send(sprintf(
                "✅ <b>Бренд забрали</b> «%s»\nВладелец: %s (%s, авто-выдача после подтверждения почты)",
                htmlspecialchars($brandTitle, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars((string) $user->getEmail(), ENT_QUOTES, 'UTF-8'),
                htmlspecialchars((string) $claim->getVerifiedVia(), ENT_QUOTES, 'UTF-8'),
            ));
            $this->addFlash('success', "Владение подтверждено! Вы стали владельцем бренда «{$brandTitle}».");
        }

        return $current ? $this->dashboard($user) : $this->redirectToRoute('app_login');
    }
}
