<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_intake_metrics extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_moderation ADD first_ready_at DATETIME DEFAULT NULL, ADD first_verified_at DATETIME DEFAULT NULL, ADD first_product_at DATETIME DEFAULT NULL, ADD first_click_at DATETIME DEFAULT NULL, ADD first_visit_at DATETIME DEFAULT NULL, ADD owner_returned_at DATETIME DEFAULT NULL, ADD observed TINYINT(1) NOT NULL DEFAULT 0, ADD is_test TINYINT(1) NOT NULL DEFAULT 0");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_moderation DROP first_ready_at, DROP first_verified_at, DROP first_product_at, DROP first_click_at, DROP first_visit_at, DROP owner_returned_at, DROP observed, DROP is_test");
    }
}
