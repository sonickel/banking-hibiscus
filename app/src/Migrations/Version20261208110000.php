<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kleiner Zustandsspeicher der App (z. B. Kontostände vor dem Abruf)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE app_state (name VARCHAR(60) NOT NULL, value LONGTEXT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (name)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE app_state');
    }
}
