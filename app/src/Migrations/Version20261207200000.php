<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Category\DefaultCategories;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kategorien, Regeln, Zuordnung und Aufteilung von Umsätzen (nur im App-Schema)';
    }

    public function up(Schema $schema): void
    {
        $opts = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB';
        $this->addSql("CREATE TABLE category (
            id INT AUTO_INCREMENT NOT NULL,
            parent_id INT DEFAULT NULL,
            name VARCHAR(80) NOT NULL,
            kind VARCHAR(10) NOT NULL,
            color VARCHAR(7) NOT NULL,
            sort INT DEFAULT 0 NOT NULL,
            INDEX idx_category_parent (parent_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_category_parent FOREIGN KEY (parent_id) REFERENCES category (id) ON DELETE CASCADE
        ) $opts");
        $this->addSql("CREATE TABLE category_rule (
            id INT AUTO_INCREMENT NOT NULL,
            category_id INT NOT NULL,
            field VARCHAR(10) NOT NULL,
            pattern VARCHAR(200) NOT NULL,
            direction SMALLINT DEFAULT 0 NOT NULL,
            priority INT DEFAULT 0 NOT NULL,
            builtin TINYINT(1) DEFAULT 0 NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_rule_category (category_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_rule_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE
        ) $opts");
        $this->addSql("CREATE TABLE tx_meta (
            umsatz_id INT NOT NULL,
            category_id INT DEFAULT NULL,
            source VARCHAR(10) DEFAULT NULL,
            rule_id INT DEFAULT NULL,
            note TEXT DEFAULT NULL,
            updated_at DATETIME NOT NULL,
            INDEX idx_meta_category (category_id),
            PRIMARY KEY (umsatz_id),
            CONSTRAINT fk_meta_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL,
            CONSTRAINT fk_meta_rule FOREIGN KEY (rule_id) REFERENCES category_rule (id) ON DELETE SET NULL
        ) $opts");
        $this->addSql("CREATE TABLE tx_split (
            id INT AUTO_INCREMENT NOT NULL,
            umsatz_id INT NOT NULL,
            category_id INT DEFAULT NULL,
            amount DECIMAL(12, 2) NOT NULL,
            note VARCHAR(255) DEFAULT NULL,
            INDEX idx_split_umsatz (umsatz_id),
            INDEX idx_split_category (category_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_split_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL
        ) $opts");

        $sort = 0;
        foreach (DefaultCategories::TREE as $id => [$name, $kind, $color, $children]) {
            $this->addSql('INSERT INTO category (id, parent_id, name, kind, color, sort) VALUES (?, NULL, ?, ?, ?, ?)', [$id, $name, $kind, $color, $sort += 10]);
            foreach ($children as $cid => $cname) {
                $this->addSql('INSERT INTO category (id, parent_id, name, kind, color, sort) VALUES (?, ?, ?, ?, ?, ?)', [$cid, $id, $cname, $kind, $color, $sort += 10]);
            }
        }
        $this->addSql('ALTER TABLE category AUTO_INCREMENT = 10000');
        foreach (DefaultCategories::RULES as $cid => [$direction, $patterns]) {
            foreach ($patterns as $p) {
                $this->addSql("INSERT INTO category_rule (category_id, field, pattern, direction, priority, builtin, created_at) VALUES (?, 'any', ?, ?, 0, 1, NOW())", [$cid, $p, $direction]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tx_split');
        $this->addSql('DROP TABLE tx_meta');
        $this->addSql('DROP TABLE category_rule');
        $this->addSql('DROP TABLE category');
    }
}
