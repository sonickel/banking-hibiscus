<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kredite: geplante jährliche Sondertilgung (Betrag und Monat)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE loan ADD planned_extra DECIMAL(12, 2) DEFAULT NULL, ADD planned_extra_month SMALLINT NOT NULL DEFAULT 7');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE loan DROP planned_extra, DROP planned_extra_month');
    }
}
