<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Töpfe: Geld für andere oder für einen Zweck, mit eigenem Stand (nur im App-Schema)';
    }

    public function up(Schema $schema): void
    {
        $opts = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB';
        $this->addSql("CREATE TABLE pot (
            id INT AUTO_INCREMENT NOT NULL,
            name VARCHAR(80) NOT NULL,
            is_foreign TINYINT(1) DEFAULT 1 NOT NULL,
            note VARCHAR(500) DEFAULT NULL,
            archived TINYINT(1) DEFAULT 0 NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) $opts");
        $this->addSql("CREATE TABLE pot_rule (
            id INT AUTO_INCREMENT NOT NULL,
            pot_id INT NOT NULL,
            field VARCHAR(10) NOT NULL,
            pattern VARCHAR(200) NOT NULL,
            direction SMALLINT DEFAULT 0 NOT NULL,
            amount DECIMAL(12, 2) DEFAULT NULL,
            purpose_contains VARCHAR(200) DEFAULT NULL,
            valid_from DATE NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_pot_rule_pot (pot_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_pot_rule_pot FOREIGN KEY (pot_id) REFERENCES pot (id) ON DELETE CASCADE
        ) $opts");
        // Topf einer ganzen Buchung; pot_id NULL mit source "manual" = bewusst kein Topf, auch nicht per Regel
        $this->addSql("CREATE TABLE tx_pot (
            umsatz_id INT NOT NULL,
            pot_id INT DEFAULT NULL,
            source VARCHAR(10) NOT NULL,
            rule_id INT DEFAULT NULL,
            INDEX idx_tx_pot_pot (pot_id),
            PRIMARY KEY (umsatz_id),
            CONSTRAINT fk_tx_pot_pot FOREIGN KEY (pot_id) REFERENCES pot (id) ON DELETE CASCADE,
            CONSTRAINT fk_tx_pot_rule FOREIGN KEY (rule_id) REFERENCES pot_rule (id) ON DELETE CASCADE
        ) $opts");
        $this->addSql("CREATE TABLE pot_entry (
            id INT AUTO_INCREMENT NOT NULL,
            pot_id INT NOT NULL,
            booked_on DATE NOT NULL,
            amount DECIMAL(12, 2) NOT NULL,
            text VARCHAR(200) NOT NULL,
            umsatz_id INT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_pot_entry_pot (pot_id),
            UNIQUE INDEX uniq_pot_entry_umsatz (umsatz_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_pot_entry_pot FOREIGN KEY (pot_id) REFERENCES pot (id) ON DELETE CASCADE
        ) $opts");
        $this->addSql('ALTER TABLE tx_split ADD pot_id INT DEFAULT NULL, ADD INDEX idx_split_pot (pot_id), ADD CONSTRAINT fk_split_pot FOREIGN KEY (pot_id) REFERENCES pot (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tx_split DROP FOREIGN KEY fk_split_pot, DROP INDEX idx_split_pot, DROP pot_id');
        $this->addSql('DROP TABLE pot_entry');
        $this->addSql('DROP TABLE tx_pot');
        $this->addSql('DROP TABLE pot_rule');
        $this->addSql('DROP TABLE pot');
    }
}
