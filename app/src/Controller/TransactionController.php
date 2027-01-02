<?php

declare(strict_types=1);

namespace App\Controller;

use App\Analysis\BalanceHistory;
use App\Analysis\ChartSize;
use App\Analysis\CombinedChart;
use App\Analysis\FlowChart;
use App\Analysis\Timeline;
use App\Category\Categorizer;
use App\Category\CategoryRepository;
use App\Category\RuleMatcher;
use App\Hibiscus\HibiscusReader;
use App\Hibiscus\Period;
use App\Hibiscus\TransactionQuery;
use App\Pot\PotRepository;
use App\Pot\PotRuleRunner;
use App\Receipt\ReceiptIngest;
use App\Receipt\ReceiptRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TransactionController extends AbstractController
{
    public function __construct(
        private readonly ReceiptRepository $receipts,
        private readonly PotRepository $pots,
        private readonly PotRuleRunner $potRules,
    ) {
    }

    #[Route('/umsaetze', name: 'app_transactions', methods: ['GET'])]
    public function index(Request $request, HibiscusReader $hibiscus, CategoryRepository $categories, Categorizer $categorizer, BalanceHistory $history): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }
        $categorizer->run();
        $all = $categories->all();

        $category = (string) $request->query->get('kategorie', '');
        [$only, $exclude] = [null, null];
        if ('ohne' === $category) {
            $exclude = $categories->categorizedIds();
        } elseif (ctype_digit($category) && isset($all[(int) $category])) {
            $only = $categories->idsForCategory((int) $category);
        } else {
            $category = '';
        }

        $period = (string) $request->query->get('zeitraum', Period::ALL);
        $period = Period::isValid($period) ? $period : Period::ALL;
        if (Period::CUSTOM === $period) {
            [$from, $to] = [self::date($request->query->get('von')), self::date($request->query->get('bis'))];
        } else {
            [$from, $to] = Period::range($period, new \DateTimeImmutable('today'));
        }

        $search = self::str($request->query->get('q'), 100);
        // Suchwörter auch in verknüpften Belegen (Artikel, Händler, Bestellnummer) suchen
        $wordIds = [];
        foreach (TransactionQuery::words($search) as $i => $word) {
            $wordIds[$i] = $this->receipts->transactionIdsMatching($word);
        }

        $query = new TransactionQuery(
            search: $search,
            accountId: ($id = (int) $request->query->get('konto')) > 0 ? $id : null,
            from: $from,
            to: $to,
            direction: \in_array($request->query->get('richtung'), ['in', 'out'], true) ? (string) $request->query->get('richtung') : null,
            page: max(1, min(100000, (int) $request->query->get('seite', '1'))),
            period: $period,
            sort: (string) $request->query->get('sort', 'datum'),
            dir: (string) $request->query->get('dir', 'desc'),
            category: $category,
            onlyIds: $only,
            excludeIds: $exclude,
            wordIds: $wordIds,
        );
        $result = $hibiscus->searchTransactions($query);
        // Verlauf im gewählten Zeitraum: Kontostand (immer alle Buchungen) und Zu-/Abgänge (nur Treffer)
        $accounts = $hibiscus->accounts();
        $today = new \DateTimeImmutable('today');
        $balance = $history->forAccounts($accounts, $query->accountId, $today);
        $daily = $result['daily'];
        $starts = array_filter([$balance['chart']?->firstDay(), [] === $daily ? null : new \DateTimeImmutable(array_key_first($daily))]);
        $time = Timeline::forPeriod($query->from, $query->to, [] === $starts ? null : min($starts),
            [] === $daily ? null : new \DateTimeImmutable(array_key_last($daily)), $today);
        $charts = ['balance' => [], 'flow' => [], 'both' => []];
        foreach (null === $time ? [] : ChartSize::all() as $size) {
            $charts['balance'][] = $balance['chart']?->build($time, $size);
            $charts['flow'][] = FlowChart::build($time, $size, $daily);
            $charts['both'][] = null === $balance['chart'] ? null : CombinedChart::build($time, $size, $balance['chart'], $daily);
        }

        $flow = ['query' => $query, 'charts' => array_map(array_filter(...), $charts), 'time' => $time, 'balance' => $balance];
        if ('flow' === $request->headers->get('X-Banking-Request')) {
            // Beim Zoomen: nur das Diagramm
            $response = $this->render('transactions/_flow.html.twig', $flow);
            $response->headers->set('Vary', 'X-Banking-Request');
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $ids = array_map(static fn (array $t) => (int) $t['id'], $result['items']);
        $meta = $categories->metaFor($ids);

        return $this->render('transactions/index.html.twig', $flow + [
            'result' => $result,
            'meta' => $meta,
            'tx_pots' => $this->potNames($ids),
            'receipt_counts' => $this->receipts->countsForTransactions($ids),
            'categories' => $all,
            'category_tree' => $categories->tree(),
            'accounts' => $accounts,
            'counts' => $hibiscus->transactionCounts(),
            'periods' => Period::CHOICES,
        ]);
    }

    /**
     * Alle Details eines Umsatzes. Für den Detailbereich wird nur der Inhalt geliefert,
     * ohne JavaScript (oder per Direktlink) die ganze Seite.
     */
    #[Route('/umsaetze/{id}', name: 'app_transaction_detail', requirements: ['id' => '\d{1,10}'], methods: ['GET'])]
    public function detail(int $id, Request $request, HibiscusReader $hibiscus, CategoryRepository $categories): Response
    {
        $t = $hibiscus->isAvailable() ? $hibiscus->transaction($id) : null;
        if (null === $t) {
            throw $this->createNotFoundException();
        }

        return $this->renderDetail($t, $request, $categories);
    }

    /**
     * Kategorie, Notiz und Aufteilung speichern. Das betrifft nur das App-Schema, nie die Bank.
     */
    #[Route('/umsaetze/{id}/kategorie', name: 'app_transaction_categorize', requirements: ['id' => '\d{1,10}'], methods: ['POST'])]
    public function categorize(int $id, Request $request, HibiscusReader $hibiscus, CategoryRepository $categories, Categorizer $categorizer): Response
    {
        $t = $hibiscus->isAvailable() ? $hibiscus->transaction($id) : null;
        if (null === $t) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('categorize'.$id, (string) $request->request->get('_csrf_token'))) {
            return $this->renderDetail($t, $request, $categories, 'Sitzung abgelaufen. Bitte noch einmal speichern.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $all = $categories->all();
        $raw = (string) $request->request->get('category', '');
        $categoryId = ctype_digit($raw) && isset($all[(int) $raw]) ? (int) $raw : null;
        $note = self::str($request->request->get('note'), 2000);

        // Aufteilung: Beträge ohne Vorzeichen eingeben, gespeichert mit dem Vorzeichen des Umsatzes
        $total = abs((float) $t['betrag']);
        $sign = (float) $t['betrag'] < 0 ? -1 : 1;
        $pots = self::potAllowed($t) ? $this->pots->all() : [];
        $splits = [];
        $sum = 0.0;
        $rows = $request->request->all('splits');
        foreach (\array_slice($rows, 0, 20) as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $amount = self::money($row['amount'] ?? null);
            $cat = isset($row['category']) && \is_string($row['category']) && ctype_digit($row['category']) && isset($all[(int) $row['category']]) ? (int) $row['category'] : null;
            if (null === $amount || $amount <= 0) {
                continue;
            }
            $sum += $amount;
            $pot = isset($row['pot']) && \is_string($row['pot']) && ctype_digit($row['pot']) && isset($pots[(int) $row['pot']]) ? (int) $row['pot'] : null;
            $splits[] = ['category_id' => $cat, 'pot_id' => $pot, 'amount' => number_format($sign * $amount, 2, '.', ''), 'note' => self::str($row['note'] ?? null, 255)];
        }
        if ($sum > $total + 0.005) {
            return $this->renderDetail($t, $request, $categories, \sprintf('Die Aufteilung (%s €) ist größer als der Umsatz (%s €).',
                number_format($sum, 2, ',', '.'), number_format($total, 2, ',', '.')), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($categoryId === ($categories->metaFor([$id])[$id]['category_id'] ?? null)) {
            $categories->setNote($id, $note);
        } else {
            $categories->setManual($id, $categoryId, $note);
        }
        $categories->replaceSplits($id, $splits);
        $potId = (int) $request->request->get('pot');
        $potId = isset($pots[$potId]) ? $potId : null;
        if ([] !== $pots && $request->request->has('pot')) {
            $this->pots->assign($id, $potId);
        }

        $message = 'Gespeichert.';
        $forCategory = $request->request->getBoolean('remember') && null !== $categoryId;
        $forPot = $request->request->getBoolean('remember_pot') && null !== $potId && !$pots[$potId]['archived'];
        if ($forCategory || $forPot) {
            // Bedingungen frei kombinierbar: Empfänger/IBAN, genauer Betrag, Verwendungszweck enthält
            $iban = RuleMatcher::normalizeIban((string) ($t['empfaenger_konto'] ?? ''));
            $name = trim((string) ($t['empfaenger_name'] ?? ''));
            $party = $request->request->getBoolean('rule_party') && ('' !== $iban || '' !== $name);
            $ruleAmount = $request->request->getBoolean('rule_amount') ? $total : null;
            $rulePurpose = (string) self::str($request->request->get('rule_purpose'), 200);
            if ($party || null !== $ruleAmount || '' !== $rulePurpose) {
                $field = $party ? ('' !== $iban ? 'iban' : 'name') : 'any';
                $pattern = $party ? ('' !== $iban ? $iban : mb_substr($name, 0, 200)) : '';
                $changed = 0;
                if ($forCategory) {
                    $categories->addRule($categoryId, $field, $pattern, $sign, $ruleAmount, $rulePurpose);
                    $changed += max(0, $categorizer->run(true));
                }
                if ($forPot) {
                    $this->pots->addRule($potId, $field, $pattern, $sign, $ruleAmount, $rulePurpose, new \DateTimeImmutable((string) $t['datum']));
                    $changed += $this->potRules->run(true);
                }
                $message = \sprintf('Gespeichert. Regel gemerkt%s.', $changed > 0 ? \sprintf(', %d weitere Umsätze zugeordnet', $changed) : '');
            }
        }

        if ('fragment' !== $request->headers->get('X-Banking-Request')) {
            $this->addFlash('success', $message);

            return $this->redirectToRoute('app_transaction_detail', ['id' => $id]);
        }

        return $this->renderDetail($hibiscus->transaction($id) ?? $t, $request, $categories, $message);
    }

    /**
     * Töpfe gibt es nur für gebuchte Euro-Umsätze auf normalen Konten: Nur die stecken im Gesamtsaldo.
     *
     * @param array<string, mixed> $t
     */
    private static function potAllowed(array $t): bool
    {
        $type = (int) ($t['konto_acctype'] ?? 0);

        return 0 === ((int) ($t['flags'] ?? 0) & HibiscusReader::UMSATZ_FLAG_NOTBOOKED) && 'EUR' === ($t['waehrung'] ?: 'EUR')
            && !($type >= 40 && $type < 50) && !($type >= 70 && $type < 80);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, list<string>> Umsatz-ID => Namen der Töpfe
     */
    private function potNames(array $ids): array
    {
        if ([] === $all = $this->pots->all()) {
            return [];
        }
        $this->potRules->run();
        $assigned = $this->pots->assignments();
        $splits = $this->pots->splits();
        $out = [];
        foreach ($ids as $id) {
            foreach (array_unique(array_filter([$assigned[$id]['pot_id'] ?? null, ...array_column($splits[$id] ?? [], 'pot_id')])) as $pot) {
                $out[$id][] = $all[$pot]['name'];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $t */
    private function renderDetail(array $t, Request $request, CategoryRepository $categories, ?string $message = null, int $status = 200): Response
    {
        $id = (int) $t['id'];
        $all = $categories->all();
        $this->potRules->run();
        $assigned = $this->pots->assignments()[$id] ?? null;
        $pot = $assigned['pot_id'] ?? null;
        $splits = $categories->splits($id);
        $partial = 'fragment' === $request->headers->get('X-Banking-Request');
        $response = $this->render($partial ? 'transactions/_detail.html.twig' : 'transactions/detail.html.twig', [
            't' => $t,
            'meta' => $categories->metaFor([$id])[$id] ?? null,
            'splits' => $splits,
            'pots' => self::potAllowed($t) ? array_filter($this->pots->all(), static fn (array $p) => !$p['archived'] || $p['id'] === $pot || \in_array($p['id'], array_column($splits, 'pot_id'), true)) : [],
            'pot' => $pot,
            'pot_by_rule' => 'rule' === ($assigned['source'] ?? null),
            'pot_names' => $this->potNames([$id])[$id] ?? [],
            'receipts' => $this->receipts->forTransaction($id),
            'kinds' => ReceiptIngest::KINDS,
            'categories' => $all,
            'category_tree' => $categories->tree(),
            'message' => $message,
            'is_error' => $status >= 400,
        ], new Response(status: $status));
        $response->headers->set('Vary', 'X-Banking-Request');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** "1.234,56", "1234.56", "12" → 1234.56; ungültig → null */
    /** Betrag wie "12,90" oder "1.234,56" (ohne Vorzeichen) */
    public static function parseAmount(mixed $value): ?float
    {
        return self::money($value);
    }

    private static function money(mixed $value): ?float
    {
        if (!\is_string($value) || !preg_match('/^\s*(\d{1,3}(?:\.\d{3})+|\d+)(?:[,.](\d{1,2}))?\s*€?\s*$/u', $value, $m)) {
            return null;
        }

        return (float) (str_replace('.', '', $m[1]).'.'.($m[2] ?? '0'));
    }

    private static function str(mixed $value, int $max): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' === $value ? null : mb_substr($value, 0, $max);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false === $date ? null : $date;
    }
}
