<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\BrandIntakeRepository;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use EasyCorp\Bundle\EasyAdminBundle\Factory\AdminContextFactory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/brand-intake', name: 'admin_brand_intake')]
#[IsGranted('ROLE_ADMIN')]
final class BrandIntakeController extends AbstractController
{
    #[Route('', name: '', methods: ['GET'])]
    public function index(
        Request $request,
        BrandIntakeRepository $inbox,
        AdminContextFactory $context,
        DashboardController $dashboard,
    ): Response {
        if (!$request->attributes->has(EA::CONTEXT_REQUEST_ATTRIBUTE)) {
            $request->attributes->set(EA::CONTEXT_REQUEST_ATTRIBUTE, $context->create($request, $dashboard, null));
        }
        $rows = $inbox->all();
        $stage = $request->query->getString('stage');
        $focus = $request->query->getString('focus');
        $byStage = array_filter($rows, static fn (array $row) => $stage === '' || $row['intake_stage'] === $stage);
        $byFocus = static fn (array $row) => $focus === '' || in_array($focus, $row['filters'], true);
        $focused = array_filter($rows, $byFocus);

        return $this->render('admin/brand_intake.html.twig', [
            'stages' => BrandIntakeRepository::STAGES,
            'filter' => $stage,
            'focus' => $focus,
            'filters' => BrandIntakeRepository::FILTERS,
            'counts' => array_count_values(array_column($focused, 'intake_stage')),
            'filterCounts' => array_count_values(array_merge(...array_column($byStage, 'filters'))),
            'total' => count($focused),
            'stageTotal' => count($byStage),
            'rows' => array_filter($byStage, $byFocus),
        ])->setPrivate()->setCache(['no_store' => true]);
    }

    #[Route('/{kind}/{id}', name: '_save', requirements: ['kind' => 'lead|registration', 'id' => '\d+'], methods: ['POST'])]
    public function save(string $kind, int $id, Request $request, BrandIntakeRepository $inbox): Response
    {
        $form = $request->request;
        if (!$this->isCsrfTokenValid("intake_{$kind}_{$id}", $form->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $stage = $form->getString('stage');
        $note = trim($form->getString('note'));
        if (!isset(BrandIntakeRepository::STAGES[$stage]) || mb_strlen($note) > 500) {
            return new Response('Проверьте этап и длину заметки (до 500 символов).', 422);
        }
        if (!$inbox->save($kind, $id, $stage, $note)) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('admin_brand_intake', ['_fragment' => $kind . '-' . $id], 303);
    }
}
