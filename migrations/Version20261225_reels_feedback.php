<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_reels_feedback extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE social_post ADD ig_publish_container VARCHAR(100) DEFAULT NULL, ADD external_url VARCHAR(512) DEFAULT NULL");
        $this->addSql("ALTER TABLE reels_consent ADD external_id VARCHAR(100) DEFAULT NULL, ADD external_url VARCHAR(512) DEFAULT NULL, ADD insights JSON DEFAULT NULL, ADD UNIQUE INDEX uniq_reels_external (external_id)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE reels_consent DROP INDEX uniq_reels_external, DROP external_id, DROP external_url, DROP insights");
        $this->addSql("ALTER TABLE social_post DROP ig_publish_container, DROP external_url");
    }
}
