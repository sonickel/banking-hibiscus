<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Benutzer mit Passwort und verschlüsseltem TOTP-Geheimnis';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE app_user (
            id INT AUTO_INCREMENT NOT NULL,
            username VARCHAR(180) NOT NULL,
            password VARCHAR(255) NOT NULL,
            totp_secret_encrypted LONGTEXT DEFAULT NULL,
            totp_enabled TINYINT(1) DEFAULT 0 NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_app_user_username (username),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE app_user');
    }
}
