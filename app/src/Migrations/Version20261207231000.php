<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207231000 extends AbstractMigration
{
    private const RULES = [
        201 => [-1, ['Miete', 'Hausgeld', 'Hausverwaltung', 'Wohnungsbau']],
        104 => [1, ['Kindergeld', 'Familienkasse']],
    ];

    public function getDescription(): string
    {
        return 'Weitere mitgelieferte Regeln (Miete, Kindergeld)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::RULES as $cid => [$direction, $patterns]) {
            foreach ($patterns as $p) {
                $this->addSql("INSERT INTO category_rule (category_id, field, pattern, direction, priority, builtin, created_at)
                    SELECT ?, 'any', ?, ?, 0, 1, NOW() FROM DUAL
                    WHERE EXISTS (SELECT 1 FROM category WHERE id = ?)
                      AND NOT EXISTS (SELECT 1 FROM category_rule WHERE builtin = 1 AND pattern = ?)", [$cid, $p, $direction, $cid, $p]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM category_rule WHERE builtin = 1 AND pattern IN ('Miete', 'Hausgeld', 'Hausverwaltung', 'Wohnungsbau', 'Kindergeld', 'Familienkasse')");
    }
}
