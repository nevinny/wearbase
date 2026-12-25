<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_selfreg_mirror extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand ADD mirror_prod_id INT DEFAULT NULL, ADD UNIQUE INDEX uniq_brand_mirror_prod (mirror_prod_id)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE brand DROP INDEX uniq_brand_mirror_prod, DROP mirror_prod_id");
    }
}
