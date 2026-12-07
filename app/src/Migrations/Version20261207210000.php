<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eigene Anzeigenamen für Konten';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE account_alias (
            konto_id INT NOT NULL,
            name VARCHAR(80) NOT NULL,
            PRIMARY KEY (konto_id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE account_alias');
    }
}
