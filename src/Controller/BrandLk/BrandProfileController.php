<?php

declare(strict_types=1);

namespace App\Controller\BrandLk;

use App\Service\Campaign\NewYearTracking;
use App\Entity\BrandDatapoint;
use App\Service\Moderation\BrandSuggestionReview;
use App\Form\BrandLk\BrandProfileFormType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/brand', name: 'brand_')]
class BrandProfileController extends BrandDashboardController
{
    #[Route('/profile', name: 'profile')]
    public function profile(
        Request $request,
        EntityManagerInterface $em,
        BrandSuggestionReview $draft,
        NewYearTracking $tracking,
    ): Response {
        $brand = $this->getActiveBrand();
        $form  = $this->createForm(BrandProfileFormType::class, $brand);
        $before = $em->getUnitOfWork()->getOriginalEntityData($brand);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $changed = $em->wrapInTransaction(static function () use ($em, $brand, $before, $form): bool {
                $changed = false;
                $em->lock($brand, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $points = $em->getRepository(BrandDatapoint::class);
                foreach (['title', 'description', 'anons', 'city', 'foundingYear', 'email', 'phone', 'address'] as $key) {
                    if ($form->get($key)->isSubmitted() && ($before[$key] ?? null) !== $brand->{'get'.ucfirst($key)}()) {
                        $points->markOwnerField($brand, $key);
                        $changed = true;
                    }
                }
                $logo = $form->get('logoFile');
                if ($brand->getLogoFile() || ($logo->has('delete') && $logo->get('delete')->getData())) {
                    $points->markOwnerField($brand, 'logo');
                    $changed = true;
                }

                return $changed;
            });
            if ($changed) {
                $tracking->recordForUser($this->getUser(), 'brand_edit');
            }
            $this->addFlash('success', 'Профиль обновлён');
            return $this->redirectToRoute('brand_profile');
        }

        return $this->render('brand_lk/profile.html.twig', [
            'brand' => $brand,
            'suggestions' => $draft->pending($brand, $this->getUser(), false),
            'form'  => $form,
        ]);
    }

    #[Route('/profile/suggestion/{id}', name: 'suggestion', methods: ['POST'])]
    public function suggestion(string $id, Request $request, BrandSuggestionReview $draft): Response
    {
        $brand = $this->getActiveBrand();
        if (!$this->isCsrfTokenValid('suggestion_'.$brand->getId().'_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $field = $draft->decide($brand, $this->getUser(), $id, $request->request->getString('action'), $request->request->getString('value'));
        } catch (\InvalidArgumentException) {
            $this->addFlash('danger', 'Проверьте значение или заполните поле вручную.');
            $field = $request->request->getString('section');
        }

        return $this->redirectToRoute($field === 'link' ? 'brand_links' : 'brand_profile');
    }
}
