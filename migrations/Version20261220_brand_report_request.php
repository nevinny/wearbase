<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220_brand_report_request extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Закрытая очередь запросов отчёта по карточке бренда';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE brand_report_request (
                id INT AUTO_INCREMENT NOT NULL,
                brand_id INT NOT NULL,
                email VARCHAR(254) NOT NULL,
                request_day DATE NOT NULL,
                created_at DATETIME NOT NULL,
                placement_requested TINYINT(1) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE INDEX uniq_report_brand_email_day (brand_id, email, request_day),
                CONSTRAINT fk_report_request_brand FOREIGN KEY (brand_id) REFERENCES brand (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE brand_report_request');
    }
}
