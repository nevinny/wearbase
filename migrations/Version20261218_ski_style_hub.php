<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Сезонный хаб /ru/style/ski-snowboard — российские бренды одежды для горных лыж и сноуборда.
 *
 * Спрос (Wordstat, Россия, 18.12.2026): «горнолыжные бренды» 5 628 показов/мес, «бренды горнолыжной
 * одежды» 2 031, «российские горнолыжные бренды» 437. Состав проверен вручную, основания по каждой
 * марке — docs/ski_season_2026-12.md. Бренды, опубликованные позже, привязывает app:brand:tag-styles
 * (константа CURATED).
 *
 * У brand_style.slug нет UNIQUE, поэтому идемпотентность — через NOT EXISTS.
 */
final class Version20261218_ski_style_hub extends AbstractMigration
{
    private const SLUG = 'ski-snowboard';

    private const BRANDS = [
        'alphaendless', 'azimuth', 'batzzilla', 'chukchabrand', 'coolzone', 'decade-clothes', 'euphoria',
        'forcelab', 'high-experience', 'qluck', 'stayer', 'suborbia', 'termit',
    ];

    private const DESCRIPTION = <<<'TXT'
Российские горнолыжные бренды делают костюмы, куртки, брюки и комбинезоны для лыж и сноуборда. Часть марок выросла из самого катания: Cool Zone появился в Санкт-Петербурге в 2011 году и специализируется на одежде для сноуборда и лыж, Decade Clothes основали сноубордисты с Камчатки, а пуховые куртки Batzzilla рассчитаны и на склон, и на город. Казанская «Чукча» выпускает горнолыжные куртки, анораки, брюки и полукомбинезоны.

У других марок горная линейка — часть большого каталога: у Stayer это серии Classic Ski и Art Ski, у московской Euphoria — женская горнолыжная коллекция с мембраной, у сибирской Suborbia — горнолыжные костюмы рядом с городской одеждой. У Azimuth есть отдельные разделы горнолыжных костюмов и брюк для сноуборда, у Termit — детские костюмы и комбинезоны.

Выбирая костюм, сравните мембрану, проклейку швов и снегозащитную юбку, а размер берите с учётом термобелья и флиса под курткой.
TXT;

    public function getDescription(): string
    {
        return 'brand_style: хаб «Горные лыжи и сноуборд» + 13 проверенных брендов';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'INSERT INTO brand_style (slug, title, description, status, ord, created_at, updated_at)
             SELECT :slug, :title, :description, :status, 0, NOW(), NOW() FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM (SELECT id FROM brand_style WHERE slug = :slug) x)',
            ['slug' => self::SLUG, 'title' => 'Горные лыжи и сноуборд', 'description' => self::DESCRIPTION, 'status' => 'active'],
        );
        $this->addSql("UPDATE brand_style SET status = 'active' WHERE slug = :slug", ['slug' => self::SLUG]);
        $this->addSql(
            'INSERT IGNORE INTO brand_style_brand (brand_style_id, brand_id)
             SELECT s.id, b.id FROM brand_style s JOIN brand b ON b.slug IN (:brands) WHERE s.slug = :slug',
            ['brands' => self::BRANDS, 'slug' => self::SLUG],
            ['brands' => ArrayParameterType::STRING],
        );
    }

    public function down(Schema $schema): void
    {
        // Снятие с публикации, а не удаление: страница отдаст 404, связи сохранятся.
        $this->addSql("UPDATE brand_style SET status = 'inactive' WHERE slug = :slug", ['slug' => self::SLUG]);
    }
}
