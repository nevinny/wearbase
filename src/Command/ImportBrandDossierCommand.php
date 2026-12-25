<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Brand;
use App\Entity\BrandImage;
use App\Entity\BrandLink;
use App\Entity\BrandRagPipeline;
use App\Entity\BrandSourceDocument;
use App\Entity\BrandSourceUrl;
use App\Service\Support\LinkTypeClassifier;
use Doctrine\ORM\EntityManagerInterface;
use Nevinny\AdminCoreBundle\Enum\Statuses;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Досье бренда, собранное вручную или агентом (по ссылке из Instagram и т.п.), → конвейер:
 * ссылки, контакты, URL-источники, факты и фото. Бренд уже должен существовать
 * (app:brand:import-leads). Нужна там, где поиск по имени даёт чужое: «Swimmer», «Okegawa».
 *
 * Заполняет только пустые поля; повторный запуск ничего не дублирует.
 *
 *   php bin/console app:brand:import-dossier var/brand-dossiers/<папка>
 */
#[AsCommand(name: 'app:brand:import-dossier', description: 'Досье бренда (dossier.json, facts.md, images/) → ссылки, источники, факты и фото')]
class ImportBrandDossierCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Папка досье');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        $d = json_decode((string) @file_get_contents($dir . '/dossier.json'), true);
        if (!is_array($d) || ($d['is_brand'] ?? null) !== true) {
            $io->error('Нет dossier.json или в нём is_brand не true.');

            return Command::FAILURE;
        }
        $brand = $this->em->getRepository(Brand::class)->findOneBy(['slug' => (string) ($d['slug'] ?? '')]);
        if ($brand === null) {
            $io->error('Бренда с таким slug нет — сначала app:brand:import-leads.');

            return Command::FAILURE;
        }

        $fields = [
            'City' => $d['city'] ?? null, 'FoundingYear' => $d['founded_year'] ?? null,
            'Email' => $d['contacts']['email'] ?? null, 'Phone' => $d['contacts']['phone'] ?? null,
        ];
        foreach ($fields as $name => $value) {
            if ($value !== null && (string) $brand->{'get' . $name}() === '') {
                $brand->{'set' . $name}((string) $value);
            }
        }

        $links = $this->addLinks($brand, $d['links'] ?? []);
        $sources = $this->addSources($brand, $d['sources'] ?? []);
        $images = $this->addImages($brand, $dir, $d['images'] ?? []);
        $fact = $this->addFacts($brand, trim((string) @file_get_contents($dir . '/facts.md')));
        $this->em->flush();

        $io->success(sprintf('%s: ссылок +%d, источников +%d, фото +%d, факты %s.', $brand->getTitle(), $links, $sources, $images, $fact ? 'добавлены' : 'без изменений'));

        return Command::SUCCESS;
    }

    /** @param list<array<string,mixed>> $rows */
    private function addLinks(Brand $brand, array $rows): int
    {
        $known = [];
        foreach ($brand->getLinks() as $link) {
            $known[rtrim((string) $link->getLinkUrl(), '/')] = true;
        }
        $added = 0;
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            if (!str_starts_with($url, 'http') || mb_strlen($url) > 255 || isset($known[rtrim($url, '/')])) {
                continue;
            }
            $known[rtrim($url, '/')] = true;
            $type = LinkTypeClassifier::classify($url);
            $link = (new BrandLink())->setBrand($brand)->setLinkUrl($url)->setLinkType($type);
            $link->setTitle(mb_substr((string) ($row['title'] ?? $type), 0, 255));
            $link->setSlug(substr(md5($type . $url), 0, 24));
            $link->setStatus(Statuses::Active);
            $brand->addLink($link);
            $this->em->persist($link);
            ++$added;
        }

        return $added;
    }

    /** @param list<array<string,mixed>> $rows */
    private function addSources(Brand $brand, array $rows): int
    {
        $repo = $this->em->getRepository(BrandSourceUrl::class);
        $tiers = [
            BrandSourceUrl::TYPE_OWN_SITE => BrandSourceUrl::TIER_OWN_SITE,
            BrandSourceUrl::TYPE_OWN_PAGE => BrandSourceUrl::TIER_OWN_SITE,
            BrandSourceUrl::TYPE_PRODUCT_SAMPLE => BrandSourceUrl::TIER_OWN_SITE,
            BrandSourceUrl::TYPE_MARKETPLACE => BrandSourceUrl::TIER_CORPUS,
            BrandSourceUrl::TYPE_CATALOG => BrandSourceUrl::TIER_CORPUS,
            BrandSourceUrl::TYPE_ARTICLE_REVIEW => BrandSourceUrl::TIER_CORPUS,
            BrandSourceUrl::TYPE_SOCIAL => BrandSourceUrl::TIER_MENTIONS,
            BrandSourceUrl::TYPE_MENTION => BrandSourceUrl::TIER_MENTIONS,
        ];
        $seen = [];
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            $type = (string) ($row['type'] ?? '');
            $hash = BrandSourceUrl::normalizeHash($url);
            // Instagram конвейер скачать не может — такой URL только копил бы ошибки.
            if (!str_starts_with($url, 'http') || !isset($tiers[$type]) || isset($seen[$hash])
                || str_contains((string) parse_url($url, PHP_URL_HOST), 'instagram.com')
                || $repo->findOneBy(['brand' => $brand, 'urlHash' => $hash]) !== null) {
                continue;
            }
            $seen[$hash] = true;
            $this->em->persist((new BrandSourceUrl())
                ->setBrand($brand)->setUrl($url)->setSourceType($type)->setTier($tiers[$type])
                ->setRelevanceScore(0.9) // проверено вручную, как в админке
                ->setStatus(BrandSourceUrl::STATUS_PENDING));
        }

        return count($seen);
    }

    /** @param list<array<string,mixed>> $rows */
    private function addImages(Brand $brand, string $dir, array $rows): int
    {
        $known = [];
        foreach ($brand->getImages() as $image) {
            $known[(string) $image->getSlug()] = true;
        }
        $added = 0;
        foreach ($rows as $i => $row) {
            $path = $dir . '/images/' . basename((string) ($row['file'] ?? ''));
            $ext = is_file($path) ? match (@getimagesize($path)['mime'] ?? null) {
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => null,
            } : null;
            if ($ext === null) {
                continue;
            }
            $hash = substr((string) sha1_file($path), 0, 12);
            $slug = BrandImage::DOSSIER_SLUG_PREFIX . $hash;
            if (isset($known[$slug])) {
                continue;
            }
            $known[$slug] = true;
            $file = $brand->getSlug() . '-' . $hash . '.' . $ext;
            $target = $this->projectDir . '/public_html/images/brands';
            if ((!is_dir($target) && !mkdir($target, 0775, true)) || !copy($path, $target . '/' . $file)) {
                throw new \RuntimeException("Не скопировать фото: {$path}");
            }
            $kind = $row['frame_kind'] ?? null;
            $image = (new BrandImage())->setPreview($file)->setImage($file)->setSortOrder($i)
                ->setFrameKind(in_array($kind, [BrandImage::FRAME_PRODUCT_PERSON, BrandImage::FRAME_PRODUCT_FLAT, BrandImage::FRAME_SCENE, BrandImage::FRAME_OTHER], true) ? $kind : null);
            $image->setSlug($slug);
            $image->setTitle(sprintf('%s — фото %d', $brand->getTitle(), $i + 1));
            $image->setStatus(Statuses::Active);
            $brand->addImage($image);
            $this->em->persist($image);
            ++$added;
        }

        return $added;
    }

    /** Факты идут в корпус как авторитетный источник, бренд — сразу на embed (как «Вставить факт-текст» в админке). */
    private function addFacts(Brand $brand, string $text): bool
    {
        $hash = hash('sha256', $text);
        if (mb_strlen($text) < 20
            || $this->em->getRepository(BrandSourceDocument::class)->findOneBy(['brand' => $brand, 'contentHash' => $hash]) !== null) {
            return false;
        }
        $this->em->persist((new BrandSourceDocument())
            ->setBrand($brand)->setUrl('manual://dossier')->setSourceType(BrandSourceUrl::TYPE_OWN_SITE)
            ->setRelevanceScore(1.0)->setCleanText($text)->setContentHash($hash)->setEmbedded(false));

        $pipeline = $this->em->getRepository(BrandRagPipeline::class)->findOneBy(['brand' => $brand]);
        if ($pipeline === null) {
            $pipeline = (new BrandRagPipeline())->setBrand($brand);
            $this->em->persist($pipeline);
        }
        $pipeline->setStatus(BrandRagPipeline::STATUS_SCRAPED)->setEmbeddedAt(null)
            ->setContentChangedAt(new \DateTime())->setLastError(null);

        return true;
    }
}
