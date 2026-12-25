<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_publication_reports extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand_report_request ADD publication_member_id INT DEFAULT NULL, ADD publication_requested_at DATETIME DEFAULT NULL, ADD publication_sent_at DATETIME DEFAULT NULL, ADD recurring_sent_at DATETIME DEFAULT NULL, ADD UNIQUE INDEX uniq_publication_member (publication_member_id, email)");
        $this->addSql("INSERT IGNORE INTO scheduled_command (environment, name, command, schedule, enabled) VALUES ('prod','Отчёты после публикации','app:brand:publication-reports --no-debug','15 10 * * *',0)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM scheduled_command WHERE command='app:brand:publication-reports --no-debug'");
        $this->addSql("ALTER TABLE brand_report_request DROP INDEX uniq_publication_member, DROP publication_member_id, DROP publication_requested_at, DROP publication_sent_at, DROP recurring_sent_at");
    }
}
