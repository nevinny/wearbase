<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_reels_review extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE social_post ADD reels_consent_id INT DEFAULT NULL, ADD reels_review JSON DEFAULT NULL, ADD UNIQUE INDEX uniq_channel_consent (channel_id,reels_consent_id)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE social_post DROP INDEX uniq_channel_consent, DROP reels_review, DROP reels_consent_id");
    }
}
