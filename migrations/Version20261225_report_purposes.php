<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_report_purposes extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_report_request ADD recurring_requested TINYINT(1) NOT NULL DEFAULT 0, ADD recurring_confirmed_at DATETIME DEFAULT NULL, ADD recurring_unsubscribed_at DATETIME DEFAULT NULL, ADD recurring_token VARCHAR(64) DEFAULT NULL, ADD report_sent_at DATETIME DEFAULT NULL, ADD UNIQUE INDEX uniq_recurring_token (recurring_token)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_report_request DROP INDEX uniq_recurring_token, DROP recurring_requested, DROP recurring_confirmed_at, DROP recurring_unsubscribed_at, DROP recurring_token, DROP report_sent_at");
    }
}
