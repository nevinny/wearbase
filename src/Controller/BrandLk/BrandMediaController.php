<?php

declare(strict_types=1);

namespace App\Controller\BrandLk;

use App\Entity\BrandImage;
use App\Service\Social\ReelsPermissions;
use App\Entity\BrandDatapoint;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/brand/media', name: 'brand_media')]
class BrandMediaController extends BrandDashboardController
{
    #[Route('', name: '')]
    public function index(ReelsPermissions $permissions): Response
    {
        $brand = $this->getActiveBrand();

        $canPermit = $this->canManageBrand($brand) && $this->getUser()->isEmailVerified();

        return $this->render('brand_lk/media.html.twig', [
            'canPermit' => $canPermit,
            'publishedReels' => $canPermit ? $permissions->published($brand) : [],
            'materials' => $canPermit ? $permissions->choices($brand) : [],
            'permission' => $canPermit ? $permissions->current($brand) : null,
            'brand'  => $brand,
            'images' => $brand->getImages(),
        ]);
    }

    #[Route('/reels', name: '_reels', methods: ['POST'])]
    public function reels(Request $request, ReelsPermissions $permissions): Response
    {
        $brand = $this->getActiveBrand(true);
        if (!$this->getUser()->isEmailVerified() || !$this->isCsrfTokenValid('reels_'.$brand->getId(), $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $permissions->record($brand, $this->getUser(), (string) $request->request->get('decision'),
                $request->request->all('materials'), $request->request->getBoolean('confirm'));
        } catch (\DomainException $error) {
            return new Response($error->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->addFlash('success', 'Выбор сохранён.');

        return $this->redirectToRoute('brand_media');
    }

    #[Route('/upload', name: '_upload', methods: ['POST'])]
    public function upload(
        Request $request,
        EntityManagerInterface $em,
        ValidatorInterface $validator,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('brand_media', (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['error' => 'Недействительный токен'], 403);
        }

        $brand = $this->getActiveBrand();

        $maxImages = $this->getActiveSubscription()?->getTariff()?->getMaxImages();
        $current   = $brand->getImages()->count();
        if ($maxImages !== null && $current >= $maxImages) {
            return $this->json(['error' => 'Достигнут лимит изображений для вашего тарифа.'], 403);
        }

        $files = $request->files->get('images', []);

        if (!is_array($files)) {
            $files = [$files];
        }

        $nextSort = $current;

        $uploaded = 0;
        $limitReached = false;
        foreach ($files as $file) {
            if (!$file) {
                continue;
            }

            // Лимит проверяем на каждый файл — иначе мультизагрузка обходит тариф
            if ($maxImages !== null && $current + $uploaded >= $maxImages) {
                $limitReached = true;
                break;
            }

            $violations = $validator->validate($file, new Image([
                'maxSize' => '5M',
                'mimeTypes' => ['image/jpeg', 'image/png', 'image/webp'],
                'mimeTypesMessage' => 'Допустимы только JPEG, PNG и WebP',
            ]));
            if ($violations->count() > 0) {
                return $this->json(['error' => $violations->get(0)->getMessage()], 422);
            }

            $image = new BrandImage();
            $image->setBrand($brand)->setSlug('');
            $image->setPreviewFile($file);
            $image->setSortOrder($nextSort++);
            $em->persist($image);
            $uploaded++;
        }

        if ($uploaded) {
            $em->getRepository(BrandDatapoint::class)->markOwnerField($brand, 'gallery');
        }
        $em->flush();

        return $this->json([
            'uploaded'      => $uploaded,
            'limit_reached' => $limitReached,
        ]);
    }

    #[Route('/delete/{id}', name: '_delete', methods: ['POST'])]
    public function delete(
        BrandImage $image,
        Request $request,
        EntityManagerInterface $em,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('brand_media', (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['error' => 'Недействительный токен'], 403);
        }

        $brand = $this->getActiveBrand();

        if ($image->getBrand() !== $brand) {
            return $this->json(['error' => 'Forbidden'], 403);
        }

        $em->getRepository(BrandDatapoint::class)->markOwnerField($brand, 'gallery');
        $em->remove($image);
        $em->flush();

        return $this->json(['ok' => true]);
    }

    #[Route('/sort', name: '_sort', methods: ['POST'])]
    public function sort(
        Request $request,
        EntityManagerInterface $em,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('brand_media', (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['error' => 'Недействительный токен'], 403);
        }

        $brand = $this->getActiveBrand();
        $order = $request->toArray()['order'] ?? [];
        $imagesById = [];

        foreach ($brand->getImages() as $image) {
            $imagesById[$image->getId()] = $image;
        }

        foreach ($order as $position => $imageId) {
            $image = $imagesById[(int) $imageId] ?? null;
            if ($image) {
                $image->setSortOrder($position);
            }
        }

        if (array_intersect($order, array_keys($imagesById))) {
            $em->getRepository(BrandDatapoint::class)->markOwnerField($brand, 'gallery');
        }
        $em->flush();

        return $this->json(['ok' => true]);
    }
}
