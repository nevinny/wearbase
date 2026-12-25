<?php

namespace App\Controller\Brands;

use App\Entity\Brand;
use App\Repository\ArticleRepository;
use App\Repository\BrandAudienceRepository;
use App\Repository\BrandRepository;
use App\Repository\BrandStyleRepository;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Service\Agent\BrandUnpublisher;
use App\Service\AdminAccess;
use App\Service\LogoCandidateService;
use App\Service\LogoFetcher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class BrandsController extends AbstractController
{
    /** Минимум ссылок в блоке «похожие бренды» — чтобы страница не была тупиком для PageRank. */
    private const MIN_SIMILAR_BRANDS = 6;

    /**
     * Порог индексации гео/стиль-хаба: тонкие (< N брендов) без кураторского контента
     * отдаём noindex,follow и не пускаем в sitemap — иначе шаблон «[бренды]+[город]»
     * в масштабе = мишень SpamBrain (docs/drmax_seo_2026_digest.md §7) и нулевой
     * information gain. Кураторский CityHub индексируется независимо от числа брендов.
     */
    public const MIN_INDEXABLE_BRANDS = 3;

    #[Route('/{_locale}/brands', name: 'brand_index', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'], defaults: ['_locale' => 'ru'])]
    public function brand_index(Request $request, BrandRepository $repo): Response
    {
        $locale = $request->getLocale(); // 'en' или 'ru'

        // Универсальные алфавиты
        $alphabets = [
            'digits' => range('0', '9'),
            'en' => range('A', 'Z'),
            'ru' => ['А','Б','В','Г','Д','Е','Ё','Ж','З','И','Й','К','Л','М','Н','О',
                'П','Р','С','Т','У','Ф','Х','Ц','Ч','Ш','Щ','Ъ','Ы','Ь','Э','Ю','Я'],
            // добавляем при необходимости: 'de', 'jp', 'zh', ...
        ];

//        $alphabet = $alphabets[$locale] ?? range('A', 'Z');
        if ($locale === 'en') {
            $displayAlphabets = [
                'digits' => $alphabets['digits'],
                'en' => $alphabets['en']
            ];
        } else {
            $displayAlphabets = [
                'digits' => $alphabets['digits'],       // английский всегда
                'en' => $alphabets['en'],       // английский всегда
                $locale => $alphabets[$locale] ?? []  // локальный алфавит
            ];
        }

        $letter = $request->query->get('letter');
        $city = $request->query->get('city');
        $style = $request->query->get('style');
        $page = max(1, (int) $request->query->get('page', 1));
        $perPage = 24;

        $baseQb = $repo->createQueryBuilder('b')
            ->andWhere('b.status = :active')
            ->setParameter('active', 'active')
        ;
        $repo->excludeForeignOrigin($baseQb);

        if ($letter) {
            $baseQb->andWhere('UPPER(SUBSTRING(b.title, 1, 1)) = :letter')
                ->setParameter('letter', strtoupper($letter));
        }

        if ($city) {
            $baseQb->andWhere('b.city = :city')
                ->setParameter('city', $city);
        }

        if ($style) {
            $baseQb->join('b.styles', 's')
                ->andWhere('s.id = :styleId OR s.slug = :styleSlug')
                ->setParameter('styleId', is_numeric($style) ? (int)$style : null)
                ->setParameter('styleSlug', is_numeric($style) ? null : $style);
        }

        $totalItemsQb = $repo->createQueryBuilder('b')
            ->select('COUNT(DISTINCT b.id)')
            ->andWhere('b.status = :active')
            ->setParameter('active', 'active');
        $repo->excludeForeignOrigin($totalItemsQb);

        if ($letter) {
            $totalItemsQb->andWhere('UPPER(SUBSTRING(b.title, 1, :letterLen)) = :letter')
                ->setParameter('letter', mb_strtoupper($letter))
                ->setParameter('letterLen', mb_strlen($letter));
        }

        if ($city) {
            $totalItemsQb->andWhere('b.city = :city')
                ->setParameter('city', $city);
        }

        if ($style) {
            $totalItemsQb->join('b.styles', 's')
                ->andWhere('s.id = :styleId OR s.slug = :styleSlug')
                ->setParameter('styleId', is_numeric($style) ? (int)$style : null)
                ->setParameter('styleSlug', is_numeric($style) ? null : $style);
        }

        $totalItems = (int) $totalItemsQb->getQuery()->getSingleScalarResult();
        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $page = min($page, $totalPages);

        $brandsQb = $repo->createQueryBuilder('b')
            ->andWhere('b.status = :active')
            ->setParameter('active', 'active');
        $repo->excludeForeignOrigin($brandsQb);

        if ($letter) {
            $brandsQb->andWhere('UPPER(SUBSTRING(b.title, 1, :letterLen)) = :letter')
                ->setParameter('letter', mb_strtoupper($letter))
                ->setParameter('letterLen', mb_strlen($letter));
        }

        if ($city) {
            $brandsQb->andWhere('b.city = :city')
                ->setParameter('city', $city);
        }

        if ($style) {
            $brandsQb->join('b.styles', 's')
                ->andWhere('s.id = :styleId OR s.slug = :styleSlug')
                ->setParameter('styleId', is_numeric($style) ? (int)$style : null)
                ->setParameter('styleSlug', is_numeric($style) ? null : $style);
        }

        // «Приоритет в выдаче» (обещание тарифов Basic/Premium): бренды с активной/триальной
        // платной подпиской поднимаются выше, внутри групп — прежний порядок по новизне.
        // GROUP BY b.id схлопывает возможные дубли от истории подписок (PK-зависимость
        // колонок — легальна в MySQL с only_full_group_by).
        $brands = $brandsQb
            ->leftJoin(\App\Entity\Subscription::class, 'sub', 'WITH', 'sub.brand = b AND sub.status IN (:subStatuses)')
            ->leftJoin('sub.tariff', 'tar', 'WITH', 'tar.priceRub > 0')
            ->setParameter('subStatuses', [\App\Entity\Subscription::STATUS_ACTIVE, \App\Entity\Subscription::STATUS_TRIAL])
            ->addSelect('MAX(tar.priceRub) AS HIDDEN paidTariff')
            ->groupBy('b.id')
            ->orderBy('paidTariff', 'DESC')
            ->addOrderBy('b.created_at', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult()
        ;

        $lettersBuilder = $repo->createQueryBuilder('b')
            ->select('b.title')
            ->andWhere('b.status = :active')
            ->setParameter('active', 'active')
            ->orderBy('b.title', 'ASC');
        $repo->excludeForeignOrigin($lettersBuilder);
        $lettersQb = $lettersBuilder->getQuery()->getArrayResult();
        $foundLetters = [];
        foreach ($lettersQb as $brandData) {
            $firstChar = mb_strtoupper(mb_substr($brandData['title'], 0, 1));
            if (!array_key_exists($firstChar, $foundLetters)) {
                $foundLetters[$firstChar] = 0;
            }
            $foundLetters[$firstChar]++;
        }

        foreach ($displayAlphabets as $localAZ => $displayAlphabet) {
            foreach ($displayAlphabet as $azLetter) {
                if (!array_key_exists($azLetter, $foundLetters)) {
                    unset($displayAlphabets[$localAZ][$azLetter]);
                }
            }
        }

        // Второй уровень: валидные двухбуквенные префиксы для выбранной буквы (напр. WA, WY)
        $currentFirstLetter = $letter ? mb_strtoupper(mb_substr($letter, 0, 1)) : null;
        $subLetters = [];
        if ($currentFirstLetter !== null) {
            foreach ($lettersQb as $brandData) {
                $title = $brandData['title'];
                if (mb_strlen($title) < 2) {
                    continue;
                }
                if (mb_strtoupper(mb_substr($title, 0, 1)) !== $currentFirstLetter) {
                    continue;
                }
                $prefix = mb_strtoupper(mb_substr($title, 0, 2));
                $subLetters[$prefix] = ($subLetters[$prefix] ?? 0) + 1;
            }
            ksort($subLetters);
        }

        // Подставляем популярные бренды, если буква не выбрана
        $featured = [];
        if (!$letter) {
            $featuredQb = $repo->createQueryBuilder('b')
                ->andWhere('b.status = :active')
                ->setParameter('active', 'active')
                ->orderBy('b.created_at', 'DESC')
                ->setMaxResults(12);
            $repo->excludeForeignOrigin($featuredQb);
            $featured = $featuredQb->getQuery()->getResult();
        }

        return $this->render('tailwind/brand/index.html.twig', [
            // Живой счётчик для меты: в шаблоне было зашито «Более 340 брендов»,
            // при фактических 2778 опубликованных. Мета видна в выдаче по головному
            // запросу категории («российские бренды одежды», 20 273 показа/мес по
            // Wordstat), и восьмикратное занижение там работает против нас.
            'publishedCount' => $repo->countPubliclyVisible(),
            'brands' => $brands,
            'featuredBrands' => $featured,
            'alphabets' => $displayAlphabets,
            'foundLetters' => $foundLetters,
            'subLetters' => $subLetters,
            'currentLetter' => $letter,
            'currentFirstLetter' => $currentFirstLetter,
            'currentCity' => $city,
            'currentStyle' => $style,
            'locale' => $locale,
            'page' => $page,
            'totalPages' => $totalPages,
            'totalItems' => $totalItems,
            'perPage' => $perPage,
        ]);
    }

    /**
     * Скрыть бренд из каталога — веб-кнопка для админа прямо на странице бренда
     * (замена сломанной TG-кнопки: вебхук Telegram→прод таймаутит). Soft-hide +
     * снятие с прод-каталога через тот же BrandUnpublisher::hide.
     */
    #[Route('/{_locale}/brands/{slug}/hide',
        name: 'brand_hide',
        requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'],
        defaults: ['_locale' => 'ru'],
        methods: ['POST'])]
    public function hide(
        #[MapEntity(mapping: ['slug' => 'slug'])] Brand $brand,
        Request $request,
        BrandUnpublisher $unpublisher,
        \App\Service\AdminAccess $adminAccess,
    ): Response {
        if (!$adminAccess->isAdmin()) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('brand_hide_' . $brand->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Неверный токен — попробуйте ещё раз.');

            return $this->redirectToRoute('brand_show', ['_locale' => $request->getLocale(), 'slug' => $brand->getSlug()]);
        }

        $res = $unpublisher->hide($brand->getId());
        $this->addFlash($res['ok'] ? 'success' : 'error',
            $res['ok'] ? sprintf('Бренд «%s» скрыт. %s', $res['title'] ?? '', $res['message'] ?? '') : ($res['message'] ?? 'Не удалось скрыть.'));

        return $this->redirectToRoute('brand_index', ['_locale' => $request->getLocale()]);
    }

    /**
     * Кандидаты логотипа для инлайн-пикера оператора на карточке бренда.
     * Live-скрейп страниц бренда (own_site/website/marketplace) → LogoExtractor.
     * Гейт — AdminAccess (main ROLE_ADMIN или admincore-сессия), как у brand_hide.
     */
    #[Route('/{_locale}/brands/{slug}/logo-candidates',
        name: 'brand_logo_candidates',
        requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'],
        defaults: ['_locale' => 'ru'],
        methods: ['GET'])]
    public function logoCandidates(
        #[MapEntity(mapping: ['slug' => 'slug'])] Brand $brand,
        AdminAccess $adminAccess,
        LogoCandidateService $candidates,
    ): JsonResponse {
        if (!$adminAccess->isAdmin()) {
            throw $this->createAccessDeniedException();
        }

        $list = array_map(static fn (array $c): array => [
            'url'    => $c['url'],
            'source' => $c['source'],
            'score'  => $c['score'],
        ], $candidates->listCandidates($brand));

        return $this->json(['candidates' => $list]);
    }

    /**
     * Закрепить выбранный/загруженный логотип бренда (ручной пик оператора).
     * Принимает либо `url` (кандидат или вставленный вручную), либо файл `logo`.
     * Ставит logoLocked=true → агент-пуш больше не перезапишет (BrandIngestService).
     */
    #[Route('/{_locale}/brands/{slug}/logo',
        name: 'brand_logo_set',
        requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'],
        defaults: ['_locale' => 'ru'],
        methods: ['POST'])]
    public function logoSet(
        #[MapEntity(mapping: ['slug' => 'slug'])] Brand $brand,
        Request $request,
        AdminAccess $adminAccess,
        LogoFetcher $fetcher,
        EntityManagerInterface $em,
    ): JsonResponse {
        if (!$adminAccess->isAdmin()) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('brand_logo_' . $brand->getId(), (string) $request->request->get('_token'))) {
            return $this->json(['ok' => false, 'error' => 'Неверный токен — обновите страницу.'], 400);
        }

        $upload = $request->files->get('logo');
        $url    = trim((string) $request->request->get('url'));

        if ($upload !== null) {
            $ext = strtolower($upload->getClientOriginalExtension() ?: $upload->guessExtension() ?: '');
            $ext = $ext === 'jpeg' ? 'jpg' : $ext;
            if (!in_array($ext, ['png', 'jpg', 'webp', 'gif', 'svg'], true)) {
                return $this->json(['ok' => false, 'error' => 'Допустимы png/jpg/webp/gif/svg.'], 422);
            }
            if ($upload->getSize() > 5 * 1024 * 1024) {
                return $this->json(['ok' => false, 'error' => 'Файл больше 5 МБ.'], 422);
            }
            $bytes = (string) file_get_contents($upload->getPathname());
        } elseif ($url !== '') {
            // Ручной пик оператора → лояльный порог (favicon=true): мелкие логотипы тоже ок.
            $data = $fetcher->download($url, true);
            if ($data === null) {
                return $this->json(['ok' => false, 'error' => 'Не удалось загрузить картинку по URL (битая/слишком вытянутая/не изображение).'], 422);
            }
            $bytes = $data['bytes'];
            $ext   = $data['ext'];
        } else {
            return $this->json(['ok' => false, 'error' => 'Не передан ни URL, ни файл.'], 400);
        }

        $filename = $fetcher->save($bytes, $ext, $brand->getId());
        $brand->setLogo($filename);
        $brand->setLogoLocked(true);
        $em->flush();

        return $this->json(['ok' => true, 'logo' => $filename, 'src' => '/images/logos/' . $filename]);
    }

    #[Route('/{_locale}/brands/{slug}',
        name: 'brand_show',
        requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'],
        defaults: ['_locale' => 'ru'])]
    public function show(#[MapEntity(mapping: ['slug' => 'slug'])]Brand $brand, BrandRepository $brandRepo, \App\Repository\BrandUserRepository $brandUserRepo, \App\Repository\ProductRepository $productRepo, \App\Service\CitySlugger $citySlugger, \App\Service\AdminAccess $adminAccess): Response
    {
        // Является ли текущий пользователь участником команды ИМЕННО этого бренда
        $isMemberOfThisBrand = false;
        if ($this->getUser() !== null) {
            $isMemberOfThisBrand = $brandUserRepo->findOneBy(['brand' => $brand, 'user' => $this->getUser()]) !== null;
        }

        // Дубль склеен в другой бренд → 301 на выжившую карточку. Проверка до статуса и
        // без исключения для привилегированных: склейка окончательна, и владелец должен
        // попадать туда же, куда все остальные (иначе правит страницу, которой нет).
        if (($survivor = $brand->getMergedInto()) !== null && $survivor->getId() !== $brand->getId()) {
            // _locale не передаём: генератор берёт его из RequestContext → посетитель
            // остаётся в своей локали, а не выбрасывается в дефолтную.
            return $this->redirectToRoute(
                'brand_show',
                ['slug' => $survivor->getSlug()],
                Response::HTTP_MOVED_PERMANENTLY,
            );
        }

        // HTTP-семантика по статусу. Привилегированным (участник бренда / админ) — превью любого.
        $isPrivileged = $isMemberOfThisBrand || $adminAccess->isAdmin();
        $status = $brand->getStatus();

        // deleted = удалён навсегда → 410 Gone (чёткий сигнал на деиндексацию, быстрее 404).
        if ($status === Statuses::Deleted && !$isPrivileged) {
            return $this->render('tailwind/brand/gone.html.twig', ['brand' => $brand])
                ->setStatusCode(Response::HTTP_GONE);
        }

        // new (в очереди дрип-публикации) / disabled (скрыт) / system публично не существуют —
        // 404, как в каталоге/sitemap (это НЕ «удалено навсегда»: бренд может опубликоваться).
        if ($status !== Statuses::Active && !$isPrivileged) {
            throw $this->createNotFoundException('Бренд не опубликован');
        }

        $brandProducts = $productRepo->findForBrandPage($brand);
        // Жёсткий граф перелинковки (только active-таргеты). Если граф дал недобор
        // (часть рёбер ведёт на ещё не опубликованные new-бренды → отфильтрованы),
        // добиваем до минимума active-кандидатами, чтобы страница не становилась
        // тупиком для внутреннего PageRank. Добор детерминирован (created_at DESC).
        $similarBrands = $brandRepo->findRelatedHard($brand);
        if (count($similarBrands) < self::MIN_SIMILAR_BRANDS) {
            $seen = array_map(static fn ($b) => $b->getId(), $similarBrands);
            foreach ($brandRepo->findSimilarBrands($brand, self::MIN_SIMILAR_BRANDS + count($seen)) as $cand) {
                if (count($similarBrands) >= self::MIN_SIMILAR_BRANDS) {
                    break;
                }
                if (!in_array($cand->getId(), $seen, true)) {
                    $similarBrands[] = $cand;
                    $seen[] = $cand->getId();
                }
            }
        }

        $brandStyles = $brand->getStyles()->toArray();
        $brandCity = $brand->getCity();

        $firstStyle = $brand->getStyles()->first();
        $styleId = $firstStyle ? $firstStyle->getId() : null;

        $styles = [];
        if ($styleId) {
            $styles = $brandRepo->createQueryBuilder('b')
                ->select('DISTINCT s.slug, s.title')
                ->leftJoin('b.styles', 's')
                ->join('b.styles', 'bs')
                ->where('s.slug IS NOT NULL')
                ->andWhere('bs.id = :styleId')
                ->setParameter('styleId', $styleId)
                ->andWhere('b.id != :brandId')
                ->setParameter('brandId', $brand->getId())
                ->setMaxResults(8)
                ->getQuery()
                ->getResult();
        }

        $cities = $brandRepo->createQueryBuilder('b')
            ->select('DISTINCT b.city')
            ->where('b.city IS NOT NULL')
            ->andWhere('b.city != \'\'')
            ->andWhere('b.city != :city')
            ->setParameter('city', $brandCity)
            ->setMaxResults(8)
            ->getQuery()
            ->getResult();
        $cities = array_column($cities, 'city');

        // FAQ (SEO задача C): аккордеон + FAQPage JSON-LD
        $faqs = $brandRepo->getEntityManager()
            ->getRepository(\App\Entity\BrandFaq::class)
            ->findByBrandOrdered($brand);

        // Краудсорс-валидация: скрытые точки (state=hidden) не показываем.
        // hiddenDp: ключи вида "{target_type}:{target_id|0}:{field}".
        $hiddenDp = [];
        foreach ($brandRepo->getEntityManager()->getRepository(\App\Entity\BrandDatapoint::class)->findHiddenByBrand($brand) as $dp) {
            $hiddenDp[$dp->getTargetType() . ':' . ($dp->getTargetId() ?? 0) . ':' . $dp->getField()] = true;
        }

        // Извлечённые атрибуты (краул→extract), сгруппированы по name для рендера.
        // Скрытые голосами (brand_attribute:{id}:value в hiddenDp) отфильтрованы.
        $attrGroups = [];
        foreach ($brandRepo->getEntityManager()->getRepository(\App\Entity\BrandAttribute::class)->findByBrand($brand) as $attr) {
            if (isset($hiddenDp['brand_attribute:' . $attr->getId() . ':value'])) {
                continue;
            }
            $attrGroups[$attr->getName()][] = ['id' => $attr->getId(), 'value' => $attr->getValue()];
        }

        // sameAsLinks для JSON-LD Organization.sameAs
        $sameAsLinks = [];
        foreach ($brand->getLinks() as $link) {
            if ($link->getLinkUrl()) {
                $sameAsLinks[] = $link->getLinkUrl();
            }
        }

        // Счётчик активных брендов для WEARBASE Organization.description
        $totalBrands = $brandRepo->count(['status' => Statuses::Active]);

        return $this->render('tailwind/brand/show.html.twig', [
            'brand' => $brand,
            'products' => $brandProducts,
            'similarBrands' => $similarBrands,
            'styles' => $styles,
            'cities' => $cities,
            // Слаг города бренда → ссылка на дедицированный city-хаб (реципрок к city→card,
            // «родительская категория» по правилу 2.12). null если города нет.
            'citySlug' => ($c = trim((string) $brandCity)) !== '' ? $citySlugger->slugify($c) : null,
            'isMemberOfThisBrand' => $isMemberOfThisBrand,
            // Бренд закрылся (tombstone): страница остаётся 200/индексируется, но с плашкой.
            'brand_closed' => $brand->isClosed(),
            'faqs' => $faqs,
            'hiddenDp' => $hiddenDp,
            'attrGroups' => $attrGroups,
            'sameAsLinks' => $sameAsLinks,
            'totalBrands' => $totalBrands,
        ]);
    }

    #[Route('/', name: 'home', priority: 10)]
    public function home(Request $request): Response
    {
        // Используем locale из cookie/LocaleListener, fallback — 'ru'
        $locale = $request->getLocale() ?: 'ru';
        $supported = ['ru', 'en', 'zh', 'ar', 'tr', 'de', 'fr', 'es', 'ko'];
        if (!in_array($locale, $supported, true)) {
            $locale = 'ru';
        }
        return $this->redirectToRoute('home_hub', ['_locale' => $locale], 302);
    }

    #[Route('/{_locale}/', name: 'home_hub', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'], defaults: ['_locale' => 'ru'])]
    public function homeHub(BrandRepository $repo, Request $request, \App\Service\CitySlugger $slugger): Response
    {
        $locale = $request->getLocale();

        $featuredBrands = $repo->findFeaturedBrands(12);

        $recentQb = $repo->createQueryBuilder('b')
            ->where('b.status = :status')
            ->setParameter('status', Statuses::Active)
            ->orderBy('b.created_at', 'DESC')
            ->setMaxResults(12);
        $repo->excludeForeignOrigin($recentQb);
        $recentBrands = $recentQb->getQuery()->getResult();

        $qb = $repo->createQueryBuilder('b')
            ->select('b.city, COUNT(b.id) as cnt')
            ->where('b.status = :status')
            ->andWhere('b.city IS NOT NULL')
            ->andWhere('b.city != \'\'')
            ->setParameter('status', Statuses::Active)
            ->groupBy('b.city')
            ->orderBy('cnt', 'DESC')
            ->setMaxResults(10);
        $repo->excludeForeignOrigin($qb);

        $topCities = $qb->getQuery()->getResult();
        foreach ($topCities as &$cityRow) {
            $cityRow['slug'] = $slugger->slugify($cityRow['city']);
        }
        unset($cityRow);

        $stylesQb = $repo->createQueryBuilder('b')
            ->select('s.id, s.slug, s.title, COUNT(DISTINCT b.id) as cnt')
            ->leftJoin('b.styles', 's')
            ->where('b.status = :status')
            ->andWhere('s.id IS NOT NULL')
            ->setParameter('status', Statuses::Active)
            ->groupBy('s.id')
            ->orderBy('cnt', 'DESC');
        $repo->excludeForeignOrigin($stylesQb);
        $styles = $stylesQb->getQuery()->getResult();
        // Ноябрь–март: горнолыжный хаб первым — по числу брендов он в топ-10 сам не попадёт.
        if (in_array((int) date('n'), [11, 12, 1, 2, 3], true)) {
            usort($styles, static fn (array $a, array $b): int => ($b['slug'] === 'ski-snowboard') <=> ($a['slug'] === 'ski-snowboard'));
        }
        $styles = array_slice($styles, 0, 10);

        $totalBrandsQb = $repo->createQueryBuilder('b')
            ->select('COUNT(b.id)')
            ->where('b.status = :status')
            ->setParameter('status', Statuses::Active);
        $repo->excludeForeignOrigin($totalBrandsQb);
        $totalBrands = $totalBrandsQb->getQuery()->getSingleScalarResult();

        return $this->render('tailwind/hub.html.twig', [
            'featuredBrands' => $featuredBrands,
            'recentBrands' => $recentBrands,
            'topCities' => $topCities,
            'topStyles' => $styles,
            'totalBrands' => $totalBrands,
            'locale' => $locale,
        ]);
    }
    #[Route('/{_locale}/cities', name: 'brand_cities', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'], defaults: ['_locale' => 'ru'])]
    public function cities(BrandRepository $repo, Request $request, \App\Service\CitySlugger $slugger): Response
    {
        $citiesQb = $repo->createQueryBuilder('b')
            ->select('b.city, COUNT(b.id) as cnt')
            ->where('b.status = :status')
            ->andWhere('b.city IS NOT NULL')
            ->andWhere('b.city != \'\'')
            ->setParameter('status', Statuses::Active)
            ->groupBy('b.city')
            ->orderBy('cnt', 'DESC')
            ->addOrderBy('b.city', 'ASC');
        $repo->excludeForeignOrigin($citiesQb);
        $cities = $citiesQb->getQuery()->getResult();

        foreach ($cities as &$city) {
            $city['slug'] = $slugger->slugify($city['city']);
        }
        unset($city);

        return $this->render('tailwind/cities.html.twig', [
            'cities' => $cities,
            'totalBrands' => array_sum(array_column($cities, 'cnt')),
            'locale' => $request->getLocale(),
        ]);
    }

    #[Route('/{_locale}/cities/{slug}', name: 'brand_city', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko', 'slug' => '[a-z0-9-]+'], defaults: ['_locale' => 'ru'])]
    public function cityShow(string $slug, BrandRepository $repo, Request $request, \App\Service\CitySlugger $slugger, \App\Repository\CityHubRepository $cityHubRepo): Response
    {
        $allCitiesQb = $repo->createQueryBuilder('b')
            ->select('DISTINCT b.city')
            ->where('b.status = :status')
            ->andWhere('b.city IS NOT NULL')
            ->andWhere('b.city != \'\'')
            ->setParameter('status', Statuses::Active);
        $repo->excludeForeignOrigin($allCitiesQb);
        $allCities = $allCitiesQb->getQuery()->getSingleColumnResult();

        $city = $slugger->resolve($slug, $allCities);
        if (!$city) {
            throw $this->createNotFoundException('Город не найден');
        }

        $brandsQb = $repo->createQueryBuilder('b')
            ->where('b.status = :status')
            ->andWhere('b.city = :city')
            ->setParameter('status', Statuses::Active)
            ->setParameter('city', $city)
            ->orderBy('b.title', 'ASC');
        $repo->excludeForeignOrigin($brandsQb);
        $brands = $brandsQb->getQuery()->getResult();

        $hub = $cityHubRepo->findActiveBySlug($slug);

        // Гейт индексации тонких хабов (docs/seo_sitewide_backlog.md HIGH-1): кураторский
        // CityHub индексируется всегда, формульный — только от MIN_INDEXABLE_BRANDS брендов.
        $indexable = count($brands) >= self::MIN_INDEXABLE_BRANDS || $hub !== null;

        // Grounded extractable-блок: топ-3 стиля среди брендов города (для «ответа в первый экран»).
        $topStyles = [];
        if ($indexable) {
            $topStylesQb = $repo->createQueryBuilder('b')
                ->select('s.title, COUNT(DISTINCT b.id) as cnt')
                ->join('b.styles', 's')
                ->where('b.status = :status')
                ->andWhere('b.city = :city')
                ->setParameter('status', Statuses::Active)
                ->setParameter('city', $city)
                ->groupBy('s.id')
                ->orderBy('cnt', 'DESC')
                ->setMaxResults(3);
            $repo->excludeForeignOrigin($topStylesQb);
            $topStyles = $topStylesQb->getQuery()->getResult();
        }

        return $this->render('tailwind/city.html.twig', [
            'city' => $city,
            'slug' => $slug,
            'brands' => $brands,
            // Кураторский SEO-контент (Москва-плацдарм и т.п.); null → формульная мета
            'hub' => $hub,
            'indexable' => $indexable,
            'topStyles' => $topStyles,
            'locale' => $request->getLocale(),
        ]);
    }

    #[Route('/{_locale}/styles', name: 'brand_styles', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko'], defaults: ['_locale' => 'ru'])]
    public function styles(BrandRepository $repo, Request $request): Response
    {
        $stylesQb = $repo->createQueryBuilder('b')
            ->select('s.slug, s.title, COUNT(DISTINCT b.id) as cnt')
            ->join('b.styles', 's')
            ->where('b.status = :status')
            ->andWhere('s.status = :status')
            ->setParameter('status', Statuses::Active)
            ->groupBy('s.id')
            ->orderBy('s.ord', 'ASC')
            ->addOrderBy('cnt', 'DESC')
            ->addOrderBy('s.title', 'ASC');
        $repo->excludeForeignOrigin($stylesQb);
        $styles = $stylesQb->getQuery()->getResult();

        return $this->render('tailwind/styles.html.twig', [
            'styles' => $styles,
            'totalBrands' => array_sum(array_column($styles, 'cnt')),
            'locale' => $request->getLocale(),
        ]);
    }

    #[Route('/{_locale}/style/{slug}', name: 'brand_style', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko', 'slug' => '[a-z0-9-]+'], defaults: ['_locale' => 'ru'])]
    public function styleShow(string $slug, BrandRepository $repo, BrandStyleRepository $styleRepo, ArticleRepository $articleRepo, Request $request): Response
    {
        $style = $styleRepo->findOneBy(['slug' => $slug]);
        if (!$style || !$style->isPublished()) {
            throw $this->createNotFoundException('Стиль не найден');
        }

        $brandsQb = $repo->createQueryBuilder('b')
            ->join('b.styles', 's')
            ->where('b.status = :status')
            ->andWhere('s.slug = :slug')
            ->setParameter('status', Statuses::Active)
            ->setParameter('slug', $slug)
            ->orderBy('b.title', 'ASC');
        $repo->excludeForeignOrigin($brandsQb);
        $brands = $brandsQb->getQuery()->getResult();

        // Пустой стиль-хаб (0 опубликованных брендов) = нет контента → 404, а не пустая 200.
        // Иначе soft-404 в sitemap жжёт индекс-бюджет (luxury/opium/beach/school/upcycle/y2k).
        // Тонкие (1-2 бренда) остаются 200, но уходят под noindex (см. $indexable ниже) —
        // это разные вещи: 404 про «нет контента», noindex про «контента мало».
        if ($brands === []) {
            throw $this->createNotFoundException('В этом стиле пока нет опубликованных брендов');
        }

        // Гейт индексации тонких хабов (docs/seo_sitewide_backlog.md HIGH-1).
        $indexable = count($brands) >= self::MIN_INDEXABLE_BRANDS;

        // Grounded extractable-блок: топ-3 города среди брендов стиля.
        $topCities = [];
        if ($indexable) {
            $topCitiesQb = $repo->createQueryBuilder('b')
                ->select('b.city, COUNT(DISTINCT b.id) as cnt')
                ->join('b.styles', 's')
                ->where('b.status = :status')
                ->andWhere('s.slug = :slug')
                ->andWhere('b.city IS NOT NULL')
                ->andWhere('b.city != \'\'')
                ->setParameter('status', Statuses::Active)
                ->setParameter('slug', $slug)
                ->groupBy('b.city')
                ->orderBy('cnt', 'DESC')
                ->setMaxResults(3);
            $repo->excludeForeignOrigin($topCitiesQb);
            $topCities = $topCitiesQb->getQuery()->getResult();
        }

        return $this->render('tailwind/style.html.twig', [
            'style' => $style,
            'slug' => $slug,
            'brands' => $brands,
            'indexable' => $indexable,
            'topCities' => $topCities,
            // Листиклы «ТОП-N брендов {стиль} — {город}»: единственный внутренний вход на них,
            // кроме noindex-пагинации блога (SEO тех-аудит 03.10 — 8 страниц-сирот).
            'articles' => $articleRepo->findListiclesByStyleSlug($slug, $request->getLocale()),
            'locale' => $request->getLocale(),
        ]);
    }

    /**
     * Фасетная страница аудитории /{_locale}/audience/{slug} (Женщины/Мужчины/Дети/
     * Унисекс — docs/geo_city_demand_2026_09.md §11: «российские бренды женской
     * одежды» и т.п. — спрос ≈4400 показов/мес, наших показов не было вообще, т.к.
     * публичной страницы не существовало). Копирует гейты styleShow один в один.
     */
    #[Route('/{_locale}/audience/{slug}', name: 'brand_audience_show', requirements: ['_locale' => 'en|ru|zh|ar|tr|de|fr|es|ko', 'slug' => '[a-z0-9-]+'], defaults: ['_locale' => 'ru'])]
    public function audienceShow(string $slug, BrandRepository $repo, BrandAudienceRepository $audienceRepo, Request $request): Response
    {
        $audience = $audienceRepo->findOneBy(['slug' => $slug]);
        if (!$audience || !$audience->isPublished()) {
            throw $this->createNotFoundException('Аудитория не найдена');
        }

        $brandsQb = $repo->createQueryBuilder('b')
            ->join('b.audiences', 'a')
            ->where('b.status = :status')
            ->andWhere('a.slug = :slug')
            ->setParameter('status', Statuses::Active)
            ->setParameter('slug', $slug)
            ->orderBy('b.title', 'ASC');
        $repo->excludeForeignOrigin($brandsQb);
        $brands = $brandsQb->getQuery()->getResult();

        // Пустая аудитория (0 опубликованных брендов) = нет контента → 404, как у стилей.
        if ($brands === []) {
            throw $this->createNotFoundException('В этой аудитории пока нет опубликованных брендов');
        }

        // Гейт индексации тонких хабов (docs/seo_sitewide_backlog.md HIGH-1): кураторское
        // description (заполняет app:seo:audience-hub) индексируется независимо от числа
        // брендов — тот же приём, что cityShow делает для кураторского CityHub.
        $indexable = count($brands) >= self::MIN_INDEXABLE_BRANDS || trim((string) $audience->getDescription()) !== '';

        // Grounded extractable-блок: топ-5 стилей и топ-5 городов среди брендов аудитории.
        $topStyles = [];
        $topCities = [];
        if ($indexable) {
            $topStylesQb = $repo->createQueryBuilder('b')
                ->select('s.title, COUNT(DISTINCT b.id) as cnt')
                ->join('b.audiences', 'a')
                ->join('b.styles', 's')
                ->where('b.status = :status')
                ->andWhere('a.slug = :slug')
                ->setParameter('status', Statuses::Active)
                ->setParameter('slug', $slug)
                ->groupBy('s.id')
                ->orderBy('cnt', 'DESC')
                ->setMaxResults(5);
            $repo->excludeForeignOrigin($topStylesQb);
            $topStyles = $topStylesQb->getQuery()->getResult();

            $topCitiesQb = $repo->createQueryBuilder('b')
                ->select('b.city, COUNT(DISTINCT b.id) as cnt')
                ->join('b.audiences', 'a')
                ->where('b.status = :status')
                ->andWhere('a.slug = :slug')
                ->andWhere('b.city IS NOT NULL')
                ->andWhere('b.city != \'\'')
                ->setParameter('status', Statuses::Active)
                ->setParameter('slug', $slug)
                ->groupBy('b.city')
                ->orderBy('cnt', 'DESC')
                ->setMaxResults(5);
            $repo->excludeForeignOrigin($topCitiesQb);
            $topCities = $topCitiesQb->getQuery()->getResult();
        }

        return $this->render('tailwind/audience.html.twig', [
            'audience' => $audience,
            'slug' => $slug,
            'brands' => $brands,
            'indexable' => $indexable,
            'topStyles' => $topStyles,
            'topCities' => $topCities,
            'locale' => $request->getLocale(),
        ]);
    }

    #[Route('/brands/a-z', name: 'brands_az')]
    public function brandsAlphabetical(Request $request, BrandRepository $brandRepository): Response
    {
        $letter = $request->query->get('letter', 'A');
        $search = $request->query->get('search', '');

        // Все буквы алфавита + цифры
        $alphabet = array_merge(
            range('A', 'Z'),
            ['0-9']
        );

        // Получаем бренды по букве или поиску
        if (!empty($search)) {
            $brands = $brandRepository->findBrandsBySearch($search);
            $currentLetter = null;
        } else {
            $brands = $brandRepository->findBrandsByLetter($letter);
            $currentLetter = $letter;
        }

        // Группируем бренды по первой букве для общего списка
        $allBrands = $brandRepository->findAllActiveBrands();
        $brandsByLetter = [];

        foreach ($allBrands as $brand) {
            $firstChar = strtoupper(substr($brand->getTitle(), 0, 1));
            if (!ctype_alpha($firstChar)) {
                $firstChar = '0-9';
            }

            if (!isset($brandsByLetter[$firstChar])) {
                $brandsByLetter[$firstChar] = [];
            }

            $brandsByLetter[$firstChar][] = [
                'title' => $brand->getTitle(),
                'slug' => $brand->getSlug(),
//                'logo' => $brand->getLogo(),
//                'isLocal' => $brand->getIsLocal(),
//                'isSustainable' => $brand->getIsSustainable(),
//                'productCount' => $brand->getProductCount(),
            ];
        }

        // Сортируем по алфавиту
        ksort($brandsByLetter);

        return $this->render('local-brands/az-index.html.twig', [
            'brands' => $brands,
            'brandsByLetter' => $brandsByLetter,
            'alphabet' => $alphabet,
            'currentLetter' => $currentLetter,
            'searchQuery' => $search,
            'totalBrands' => count($allBrands),
        ]);
    }

}
