<?php

declare(strict_types=1);

namespace App\Category;

use App\Hibiscus\HibiscusReader;

/**
 * Ordnet einen Umsatz anhand von Regeln einer Kategorie zu (ohne KI, wie bei WISO).
 * Reihenfolge: Zahlung an eigene Konten (Umbuchung, Kreditrate, Bausparen), dann eigene Regeln, dann mitgelieferte;
 * bei gleicher Priorität gewinnt der längere (genauere) Suchbegriff.
 */
final class RuleMatcher
{
    /** @var list<array{id: int, category_id: int, field: string, pattern: string, direction: int}> */
    private array $rules;

    /** @var array<string, int> eigene IBAN => Kategorie */
    private array $ownIbans = [];

    /**
     * @param list<array<string, mixed>>                                         $rules
     * @param array{transfer?: list<string>, loan?: list<string>, saving?: list<string>} $ownIbans
     */
    public function __construct(array $rules, array $ownIbans = [])
    {
        usort($rules, static fn (array $a, array $b) => [(int) $b['priority'], mb_strlen((string) $b['pattern']), (int) $a['id']]
            <=> [(int) $a['priority'], mb_strlen((string) $a['pattern']), (int) $b['id']]);
        $this->rules = array_map(static fn (array $r) => [
            'id' => (int) $r['id'],
            'category_id' => (int) $r['category_id'],
            'field' => (string) $r['field'],
            'pattern' => mb_strtolower(trim((string) $r['pattern'])),
            'direction' => (int) $r['direction'],
        ], array_values(array_filter($rules, static fn (array $r) => '' !== trim((string) $r['pattern']))));
        $map = ['transfer' => DefaultCategories::TRANSFER, 'loan' => DefaultCategories::LOAN_RATE, 'saving' => DefaultCategories::SAVING];
        foreach ($map as $kind => $category) {
            foreach ($ownIbans[$kind] ?? [] as $iban) {
                if ('' !== ($n = self::normalizeIban($iban))) {
                    $this->ownIbans[$n] = $category;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $tx Felder aus Hibiscus (empfaenger_name, empfaenger_konto, zweck…, art, betrag)
     *
     * @return array{category_id: int, rule_id: ?int}|null
     */
    public function match(array $tx): ?array
    {
        $iban = self::normalizeIban((string) ($tx['empfaenger_konto'] ?? ''));
        if ('' !== $iban && isset($this->ownIbans[$iban])) {
            return ['category_id' => $this->ownIbans[$iban], 'rule_id' => null];
        }
        $amount = (float) ($tx['betrag'] ?? 0);
        $name = mb_strtolower((string) ($tx['empfaenger_name'] ?? ''));
        $purpose = mb_strtolower($tx['zweck_full'] ?? HibiscusReader::joinPurpose($tx));
        $any = $name."\n".$purpose."\n".mb_strtolower((string) ($tx['art'] ?? ''));

        foreach ($this->rules as $rule) {
            if (($rule['direction'] < 0 && $amount >= 0) || ($rule['direction'] > 0 && $amount <= 0)) {
                continue;
            }
            $hit = match ($rule['field']) {
                'iban' => '' !== $iban && $iban === self::normalizeIban($rule['pattern']),
                'name' => str_contains($name, $rule['pattern']),
                'purpose' => str_contains($purpose, $rule['pattern']),
                default => str_contains($any, $rule['pattern']),
            };
            if ($hit) {
                return ['category_id' => $rule['category_id'], 'rule_id' => $rule['id']];
            }
        }

        return null;
    }

    public static function normalizeIban(string $iban): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $iban));
    }
}
