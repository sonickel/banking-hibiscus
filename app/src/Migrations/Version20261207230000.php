<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Prognose: Status erkannter Serien und geplante Einträge';
    }

    public function up(Schema $schema): void
    {
        $opts = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB';
        $this->addSql("CREATE TABLE recurring_state (
            series_key VARCHAR(191) NOT NULL,
            status VARCHAR(10) NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (series_key)
        ) $opts");
        $this->addSql("CREATE TABLE planned_entry (
            id INT AUTO_INCREMENT NOT NULL,
            name VARCHAR(80) NOT NULL,
            amount DECIMAL(12, 2) NOT NULL,
            repeat_every VARCHAR(12) NOT NULL,
            next_date DATE NOT NULL,
            end_date DATE DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) $opts");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE planned_entry');
        $this->addSql('DROP TABLE recurring_state');
    }
}
