<?php

declare(strict_types=1);

namespace App\Controller\Account;

use App\Service\Campaign\NewYearBrandReport;
use App\Service\Campaign\NewYearGifts;
use App\Service\Campaign\NewYearTracking;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class NewYearReportController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/account/new-year/brand', name: 'ny_brand_report', methods: ['GET'])]
    public function __invoke(Request $request, NewYearGifts $gifts, NewYearBrandReport $reports, NewYearTracking $tracking): Response
    {
        if (!$gifts->isActive()) {
            return $this->redirectToRoute('account_dashboard');
        }

        $user = $this->getUser();
        $report = $reports->forUser($user, $request->query->has('brand') ? $request->query->getInt('brand') : null);
        if (!$report) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('campaign/brand_report.html.twig', $report);
        $tracking->recordForUser($user, 'report_view');

        return $response;
    }
}
