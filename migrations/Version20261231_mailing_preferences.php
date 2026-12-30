<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231_mailing_preferences extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE newsletter_subscriber ADD requested_at DATETIME DEFAULT NULL, ADD verification_sent_at DATETIME DEFAULT NULL, ADD consent_text LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE brand_marketing_consent ADD verification_sent_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE brand_marketing_consent DROP verification_sent_at');
        $this->addSql('ALTER TABLE newsletter_subscriber DROP requested_at, DROP verification_sent_at, DROP consent_text');
    }
}
