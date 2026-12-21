<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221_brand_report_opt_in extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Подтверждение почты, отдельное согласие на письма для брендов и отзыв согласия';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE brand_report_request
                ADD confirmation_hash VARCHAR(64) DEFAULT NULL,
                ADD confirmation_sent_at DATETIME DEFAULT NULL,
                ADD confirmation_expires_at DATETIME DEFAULT NULL,
                ADD email_verified_at DATETIME DEFAULT NULL,
                ADD marketing_requested TINYINT(1) NOT NULL DEFAULT 0,
                ADD marketing_consent LONGTEXT DEFAULT NULL,
                ADD unsubscribe_token VARCHAR(64) DEFAULT NULL,
                ADD unsubscribed_at DATETIME DEFAULT NULL,
                ADD UNIQUE INDEX uniq_report_confirmation (confirmation_hash),
                ADD UNIQUE INDEX uniq_report_unsubscribe (unsubscribe_token)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE brand_report_request
                DROP confirmation_hash, DROP confirmation_sent_at, DROP confirmation_expires_at,
                DROP email_verified_at, DROP marketing_requested, DROP marketing_consent,
                DROP unsubscribe_token, DROP unsubscribed_at
        SQL);
    }
}
