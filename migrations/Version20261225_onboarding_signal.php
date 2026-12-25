<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_onboarding_signal extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_moderation ADD recheck_requested_at DATETIME DEFAULT NULL, ADD settle_after DATETIME DEFAULT NULL, ADD state_hash VARCHAR(32) DEFAULT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_moderation DROP recheck_requested_at, DROP settle_after, DROP state_hash");
    }
}
