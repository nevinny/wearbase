<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Brand;
use App\Entity\BrandAttribute;
use App\Entity\BrandDatapoint;
use App\Entity\BrandLink;
use App\Entity\BrandModeration;
use App\Entity\BrandUser;
use App\Entity\User;
use App\Service\LogoFetcher;
use App\Service\Support\LinkTypeClassifier;
use App\Service\Support\PublicSource;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class BrandSuggestionReview
{
    private const ATTRIBUTES = ['style', 'category', 'collection'];

    public function __construct(private EntityManagerInterface $em, private LogoFetcher $logos) {}

    public function pending(Brand $brand, User $user, ?bool $links): array
    {
        $review = $this->em->getRepository(BrandModeration::class)->findOneByBrand($brand);
        if (!$review || $review->getSource() !== BrandModeration::SOURCE_SELF_REGISTER || $brand->isMerged()
            || in_array($review->getStatus(), [BrandModeration::STATUS_REJECTED, BrandModeration::STATUS_ARCHIVED], true)) {
            return [];
        }
        $membership = $this->em->getRepository(BrandUser::class)->findOneBy(compact('brand', 'user'));
        if (!$membership?->isAccepted() || !$membership->isOwner()) {
            return [];
        }

        return array_filter($review->getSuggestions(), function (array $row) use ($brand, $links): bool {
            if (isset($row['decision']) || $row['expires'] <= time()) {
                return false;
            }
            $field = $row['field'];
            if ($links !== null && ($field === 'link') !== $links) {
                return false;
            }
            if ($field === 'link') {
                return !(new BrandLink())->setLinkUrl($row['value'])->duplicatesActiveLink($brand);
            }
            if (in_array($field, self::ATTRIBUTES, true)) {
                return true;
            }
            $type = in_array($field, BrandDatapoint::FIELDS[BrandDatapoint::TYPE_CONTACT], true)
                ? BrandDatapoint::TYPE_CONTACT : BrandDatapoint::TYPE_PROFILE;

            return !($field === 'logo' && $brand->isLogoLocked()) && !$brand->{'get'.ucfirst($field)}()
                && !$this->em->getRepository(BrandDatapoint::class)->isOwnerProvenance($brand, $type, null, $field);
        });
    }

    public function decide(Brand $brand, User $user, string $id, string $action, string $input): string
    {
        $row = $this->pending($brand, $user, null)[$id] ?? throw new NotFoundHttpException();
        if (!in_array($action, ['skip', 'accept', 'edit'], true)) {
            throw new \InvalidArgumentException();
        }
        $value = trim($action === 'edit' ? $input : $row['value']);
        $logo = null;
        if ($row['field'] === 'logo' && $action !== 'skip') {
            $logo = $this->logos->download($value, publicRaster: true) ?? throw new \InvalidArgumentException();
        }

        return $this->em->wrapInTransaction(function () use ($brand, $user, $id, $action, $value, $logo): string {
            $this->em->refresh($brand, LockMode::PESSIMISTIC_WRITE);
            $review = $this->em->getRepository(BrandModeration::class)->findOneByBrand($brand);
            $this->em->refresh($review, LockMode::PESSIMISTIC_WRITE);
            $field = $this->pending($brand, $user, null)[$id]['field'] ?? throw new NotFoundHttpException();
            if ($action !== 'skip') {
                $this->apply($brand, $field, $value, $logo);
            }
            $rows = $review->getSuggestions();
            $rows[$id] = ['decision' => $action];
            $review->setSuggestions($rows);

            return $field;
        });
    }

    private function apply(Brand $brand, string $field, string $value, ?array $logo): void
    {
        $points = $this->em->getRepository(BrandDatapoint::class);
        $max = $this->em->getClassMetadata(Brand::class)->hasField($field)
            ? $this->em->getClassMetadata(Brand::class)->getFieldMapping($field)->length : 255;
        if ($value === '' || ($field !== 'logo' && $max && mb_strlen($value) > $max)
            || ($field === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL))
            || ($field === 'phone' && !preg_match('/^\+?[\d ()-]+$/D', $value))
            || ($field === 'foundingYear' && (!preg_match('/^[1-9]\d{3}$/D', $value) || $value > date('Y')))) {
            throw new \InvalidArgumentException();
        }
        if ($field === 'link') {
            $type = LinkTypeClassifier::classify($value);
            $link = (new BrandLink())->setBrand($brand)->setLinkType($type)->setLinkUrl($value);
            if (!PublicSource::allows($value) || $link->duplicatesActiveLink($brand)
                || $brand->getActiveLinks()->count() >= BrandLink::MAX_LINKS_PER_BRAND) {
                throw new \InvalidArgumentException();
            }
            $link->setSlug(substr(md5($type . $value), 0, 24));
            $this->em->persist($link);
            $this->em->flush();
            $points->markOwnerLink($link);
        } elseif (in_array($field, self::ATTRIBUTES, true)) {
            $attribute = $this->em->getRepository(BrandAttribute::class)->findOneBy(['brand' => $brand, 'name' => $field, 'value' => $value])
                ?? (new BrandAttribute())->setBrand($brand)->setName($field)->setValue($value);
            $this->em->persist($attribute->setProvenance(BrandAttribute::PROV_OWNER));
        } else {
            if ($field === 'logo') {
                $value = $this->logos->save($logo['bytes'], $logo['ext'], $brand->getId());
                $brand->setLogoLocked(true);
            }
            $brand->{'set'.ucfirst($field)}($value);
            $points->markOwnerField($brand, $field);
        }
    }
}
