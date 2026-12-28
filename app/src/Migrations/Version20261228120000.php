<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Benutzer: verknüpftes Pocket-ID-Konto (Anmeldung mit Passkey)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD oidc_subject VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_oidc_subject ON app_user (oidc_subject)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_app_user_oidc_subject ON app_user');
        $this->addSql('ALTER TABLE app_user DROP oidc_subject');
    }
}
