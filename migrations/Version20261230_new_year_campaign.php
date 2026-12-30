<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230_new_year_campaign extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE email_campaign (code VARCHAR(48) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->addSql('CREATE TABLE campaign_recipient (
            id INT AUTO_INCREMENT PRIMARY KEY, campaign_id VARCHAR(48) NOT NULL, user_id INT NOT NULL,
            email_hash VARCHAR(64) NOT NULL, segment VARCHAR(12) NOT NULL, token VARCHAR(32) NOT NULL UNIQUE,
            bot_token VARCHAR(32) NOT NULL UNIQUE, task_id VARCHAR(128) DEFAULT NULL UNIQUE, reserved_at DATETIME NOT NULL, sent_at DATETIME DEFAULT NULL,
            telegram_hash VARCHAR(64) DEFAULT NULL UNIQUE,
            UNIQUE KEY campaign_user (campaign_id, user_id), UNIQUE KEY campaign_email (campaign_id, email_hash),
            FOREIGN KEY (campaign_id) REFERENCES email_campaign(code),
            FOREIGN KEY (user_id) REFERENCES client(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->addSql('CREATE TABLE campaign_event (
            id INT AUTO_INCREMENT PRIMARY KEY, recipient_id INT NOT NULL, kind VARCHAR(32) NOT NULL, occurred_at DATETIME NOT NULL,
            UNIQUE KEY campaign_first_event (recipient_id, kind),
            FOREIGN KEY (recipient_id) REFERENCES campaign_recipient(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->addSql('CREATE TABLE campaign_account_event (
            id INT AUTO_INCREMENT PRIMARY KEY, campaign_code VARCHAR(48) NOT NULL, user_id INT NOT NULL,
            segment VARCHAR(12) NOT NULL, kind VARCHAR(32) NOT NULL, occurred_at DATETIME NOT NULL,
            UNIQUE KEY account_first_event (campaign_code, user_id, kind),
            FOREIGN KEY (user_id) REFERENCES client(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE campaign_account_event');
        $this->addSql('DROP TABLE campaign_event');
        $this->addSql('DROP TABLE campaign_recipient');
        $this->addSql('DROP TABLE email_campaign');
    }
}
