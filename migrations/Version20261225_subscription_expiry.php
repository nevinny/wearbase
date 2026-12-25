<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225_subscription_expiry extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO scheduled_command (environment, name, command, schedule, enabled)
            SELECT 'prod', 'Истечение подписок', 'app:subscription:expire --no-debug', '17 3 * * *', 1
            WHERE NOT EXISTS (SELECT 1 FROM scheduled_command WHERE command LIKE 'app:subscription:expire%')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM scheduled_command WHERE environment = 'prod' AND name = 'Истечение подписок'
            AND command = 'app:subscription:expire --no-debug' AND schedule = '17 3 * * *' AND enabled = 1");
    }
}
