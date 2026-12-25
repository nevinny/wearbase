<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_reels_consent extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE reels_consent (id INT AUTO_INCREMENT PRIMARY KEY, brand_id INT NOT NULL, user_id INT NOT NULL, decision VARCHAR(12) NOT NULL, wording TEXT NOT NULL, version VARCHAR(64) NOT NULL, materials JSON NOT NULL, created_at DATETIME NOT NULL, INDEX idx_reels_consent (brand_id, id))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DROP TABLE reels_consent");
    }
}
