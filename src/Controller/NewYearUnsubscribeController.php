<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\NewsletterSubscriberRepository;
use App\Service\BrandReportInbox;
use App\Service\Campaign\NewYearTracking;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class NewYearUnsubscribeController extends AbstractController
{
    #[Route('/e/ny/unsubscribe/{token}/{subscription}', name: 'ny_unsubscribe', methods: ['GET', 'POST'],
        requirements: ['token' => '[a-f0-9]{32}', 'subscription' => '[a-f0-9]{64}'])]
    public function __invoke(
        string $token, string $subscription, Request $request, NewYearTracking $tracking,
        NewsletterSubscriberRepository $newsletter, BrandReportInbox $inbox, Connection $db, EntityManagerInterface $em,
    ): Response {
        $recipient = $tracking->recipient($token);
        if (!$recipient || !$recipient['sent_at']) {
            throw $this->createNotFoundException();
        }
        $brand = $recipient['segment'] === 'brand';
        $subscriber = $brand ? null : $newsletter->findOneBy(['unsubscribeToken' => $subscription]);
        $email = $brand ? $db->fetchOne(
            'SELECT email FROM brand_marketing_consent WHERE unsubscribe_token = ?
             UNION ALL SELECT email FROM brand_report_request WHERE unsubscribe_token = ? LIMIT 1',
            [$subscription, $subscription],
        ) : $subscriber?->getEmail();
        if (!$email || !hash_equals($recipient['email_hash'], hash('sha256', strtolower(trim($email))))) {
            throw $this->createNotFoundException();
        }

        $done = $request->isMethod('POST');
        if ($done) {
            if ($request->request->get('List-Unsubscribe') !== 'One-Click'
                && !$this->isCsrfTokenValid('ny_unsubscribe', $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $db->transactional(function () use ($subscriber, $em, $subscription, $inbox, $tracking, $token): void {
                if ($subscriber) {
                    if ($subscriber->isActive()) {
                        $subscriber->unsubscribe();
                        $em->flush();
                        $tracking->record($token, 'unsubscribe');
                    }
                } elseif ($inbox->unsubscribe($subscription)) {
                    $tracking->record($token, 'unsubscribe');
                }
            });
        }

        return $this->render('emails/ny2027/unsubscribe.html.twig', compact('brand', 'done'), new Response('', 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex',
        ]));
    }
}
