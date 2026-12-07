<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kredite mit Basisdaten';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE loan (
            id INT AUTO_INCREMENT NOT NULL,
            konto_id INT DEFAULT NULL,
            name VARCHAR(80) NOT NULL,
            principal DECIMAL(12, 2) NOT NULL,
            interest_rate DECIMAL(6, 3) NOT NULL,
            monthly_rate DECIMAL(10, 2) NOT NULL,
            start_date DATE NOT NULL,
            fixed_until DATE DEFAULT NULL,
            note TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_loan_konto (konto_id),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE loan');
    }
}
