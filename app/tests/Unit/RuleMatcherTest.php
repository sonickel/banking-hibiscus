<?php

namespace App\Tests\Unit;

use App\Category\DefaultCategories;
use App\Category\RuleMatcher;
use PHPUnit\Framework\TestCase;

final class RuleMatcherTest extends TestCase
{
    private static function builtin(): array
    {
        $rules = [];
        $id = 1;
        foreach (DefaultCategories::RULES as $cat => [$dir, $patterns]) {
            foreach ($patterns as $p) {
                $rules[] = ['id' => $id++, 'category_id' => $cat, 'field' => 'any', 'pattern' => $p, 'direction' => $dir, 'priority' => 0];
            }
        }

        return $rules;
    }

    public function testBuiltinRulesPreferLongerPatterns(): void
    {
        $m = new RuleMatcher(self::builtin());
        self::assertSame(801, $m->match(['empfaenger_name' => 'Amazon Prime', 'zweck' => 'Mitgliedschaft', 'betrag' => -8.99])['category_id']);
        self::assertSame(601, $m->match(['empfaenger_name' => 'Amazon EU S.a r.l.', 'zweck' => 'Bestellung', 'betrag' => -44.9])['category_id']);
        self::assertSame(703, $m->match(['empfaenger_name' => 'Allianz Versicherungs-AG', 'zweck' => 'Beitrag Kfz-Versicherung', 'betrag' => -16.5])['category_id']);
        self::assertSame(101, $m->match(['empfaenger_name' => 'Arbeitgeber GmbH', 'zweck' => 'LOHN/GEHALT 11/2026', 'betrag' => 2400])['category_id']);
        // Richtung: eine Gutschrift von Amazon ist kein Einkauf
        self::assertNull($m->match(['empfaenger_name' => 'Amazon EU', 'zweck' => 'Erstattung', 'betrag' => 20]));
    }

    public function testOwnRulesWinAndOwnAccounts(): void
    {
        $rules = self::builtin();
        $rules[] = ['id' => 999, 'category_id' => 605, 'field' => 'iban', 'pattern' => 'DE02 1203 0000 0000 2020 51', 'direction' => 0, 'priority' => 100];
        $m = new RuleMatcher($rules, ['transfer' => ['DE89370400440532013000'], 'loan' => ['DE11500105175407324931']]);

        self::assertSame(['category_id' => 605, 'rule_id' => 999], $m->match(['empfaenger_name' => 'Amazon', 'empfaenger_konto' => 'DE02120300000000202051', 'betrag' => -10]));
        self::assertSame(DefaultCategories::TRANSFER, $m->match(['empfaenger_konto' => 'de89 3704 0044 0532 0130 00', 'betrag' => -500])['category_id']);
        self::assertSame(DefaultCategories::LOAN_RATE, $m->match(['empfaenger_konto' => 'DE11500105175407324931', 'betrag' => -650])['category_id']);
    }

    public function testCombinedConditionsAmountAndPurpose(): void
    {
        $iban = 'DE02120300000000202051';
        $rules = [
            ['id' => 1, 'category_id' => 901, 'field' => 'iban', 'pattern' => $iban, 'amount' => null, 'purpose_contains' => null, 'direction' => -1, 'priority' => 100],
            ['id' => 2, 'category_id' => 702, 'field' => 'iban', 'pattern' => $iban, 'amount' => '12.90', 'purpose_contains' => null, 'direction' => -1, 'priority' => 100],
            ['id' => 3, 'category_id' => 801, 'field' => 'any', 'pattern' => '', 'amount' => null, 'purpose_contains' => 'Jahresbeitrag', 'direction' => 0, 'priority' => 100],
        ];
        $m = new RuleMatcher($rules);
        // Gleiches Konto: genauer Betrag gewinnt vor der allgemeinen IBAN-Regel
        self::assertSame(702, $m->match(['empfaenger_konto' => $iban, 'betrag' => -12.9])['category_id']);
        self::assertSame(901, $m->match(['empfaenger_konto' => $iban, 'betrag' => -30])['category_id']);
        // Nur Zweck als Bedingung
        self::assertSame(801, $m->match(['empfaenger_name' => 'Verein', 'zweck' => 'JAHRESBEITRAG 2027', 'betrag' => -60])['category_id']);
        self::assertNull($m->match(['empfaenger_name' => 'Verein', 'zweck' => 'Spende', 'betrag' => -60]));
    }
}
