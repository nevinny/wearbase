<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223_brand_intake extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Этап общения и заметка администратора по обращениям брендов';
    }

    public function up(Schema $schema): void
    {
        foreach (['landing_lead', 'brand_moderation'] as $table) {
            $this->addSql("ALTER TABLE $table
                ADD intake_stage VARCHAR(16) NOT NULL DEFAULT 'new',
                ADD intake_note VARCHAR(500) DEFAULT NULL,
                ADD intake_updated_at DATETIME DEFAULT NULL");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['landing_lead', 'brand_moderation'] as $table) {
            $this->addSql("ALTER TABLE $table DROP intake_stage, DROP intake_note, DROP intake_updated_at");
        }
    }
}
