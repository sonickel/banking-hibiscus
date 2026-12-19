<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bausparverträge (manuell, Sparraten werden aus den Buchungen erkannt)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE bauspar (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, target_sum DECIMAL(12, 2) NOT NULL,
            balance DECIMAL(12, 2) NOT NULL, balance_date DATE NOT NULL, match_text VARCHAR(100) NOT NULL, min_pct DECIMAL(5, 2) NOT NULL DEFAULT 40,
            annual_fee DECIMAL(8, 2) DEFAULT NULL, note TEXT DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(id))
            DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE bauspar');
    }
}
