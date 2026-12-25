<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_brand_event_daily extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE brand_event_daily (id INT AUTO_INCREMENT PRIMARY KEY, brand_id INT NOT NULL, day DATE NOT NULL, event_type VARCHAR(24) NOT NULL, cnt INT NOT NULL, UNIQUE INDEX uniq_brand_day_event (brand_id,day,event_type), INDEX idx_event_start (event_type,day), CONSTRAINT fk_event_brand FOREIGN KEY (brand_id) REFERENCES brand(id) ON DELETE CASCADE) ENGINE=InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DROP TABLE brand_event_daily");
    }
}
