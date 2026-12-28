<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Regeln mit zusätzlichen Bedingungen: genauer Betrag und Verwendungszweck enthält';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE category_rule ADD amount DECIMAL(12, 2) DEFAULT NULL, ADD purpose_contains VARCHAR(200) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE category_rule DROP amount, DROP purpose_contains');
    }
}
