<?php

declare(strict_types=1);

namespace App\Controller\BrandLk;

use App\Entity\BrandDatapoint;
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
    ): Response {
        $brand = $this->getActiveBrand();
        $form  = $this->createForm(BrandProfileFormType::class, $brand);
        $before = $em->getUnitOfWork()->getOriginalEntityData($brand);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->wrapInTransaction(static function () use ($em, $brand, $before, $form): void {
                $em->lock($brand, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $points = $em->getRepository(BrandDatapoint::class);
                foreach (['title', 'description', 'anons', 'city', 'email', 'phone', 'address'] as $key) {
                    if ($form->get($key)->isSubmitted() && ($before[$key] ?? null) !== $brand->{'get'.ucfirst($key)}()) {
                        $points->markOwnerField($brand, $key);
                    }
                }
                $logo = $form->get('logoFile');
                if ($brand->getLogoFile() || ($logo->has('delete') && $logo->get('delete')->getData())) {
                    $points->markOwnerField($brand, 'logo');
                }
            });
            $this->addFlash('success', 'Профиль обновлён');
            return $this->redirectToRoute('brand_profile');
        }

        return $this->render('brand_lk/profile.html.twig', [
            'brand' => $brand,
            'form'  => $form,
        ]);
    }
}
