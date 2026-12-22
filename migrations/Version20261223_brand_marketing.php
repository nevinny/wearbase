<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223_brand_marketing extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Добровольная подписка представителей брендов с лендинга и при регистрации';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE brand_marketing_consent (
                id INT AUTO_INCREMENT NOT NULL,
                email VARCHAR(255) NOT NULL,
                source VARCHAR(32) NOT NULL,
                consent_text LONGTEXT NOT NULL,
                requested_at DATETIME NOT NULL,
                confirmation_hash VARCHAR(64) DEFAULT NULL,
                confirmed_at DATETIME DEFAULT NULL,
                unsubscribe_token VARCHAR(64) DEFAULT NULL,
                unsubscribed_at DATETIME DEFAULT NULL,
                PRIMARY KEY (id),
                INDEX idx_brand_marketing_email (email),
                UNIQUE INDEX uniq_brand_marketing_confirmation (confirmation_hash),
                UNIQUE INDEX uniq_brand_marketing_unsubscribe (unsubscribe_token)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE brand_marketing_consent');
    }
}
