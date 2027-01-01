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
use App\Receipt\ReceiptIngest;
use App\Receipt\ReceiptRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TransactionController extends AbstractController
{
    public function __construct(private readonly ReceiptRepository $receipts)
    {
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
            $splits[] = ['category_id' => $cat, 'amount' => number_format($sign * $amount, 2, '.', ''), 'note' => self::str($row['note'] ?? null, 255)];
        }
        if ($sum > $total + 0.005) {
            return $this->renderDetail($t, $request, $categories, \sprintf('Die Aufteilung (%s €) ist größer als der Umsatz (%s €).',
                number_format($sum, 2, ',', '.'), number_format($total, 2, ',', '.')), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $categories->setManual($id, $categoryId, $note);
        $categories->replaceSplits($id, $splits);

        $message = 'Gespeichert.';
        if ($request->request->getBoolean('remember') && null !== $categoryId) {
            // Bedingungen frei kombinierbar: Empfänger/IBAN, genauer Betrag, Verwendungszweck enthält
            $iban = RuleMatcher::normalizeIban((string) ($t['empfaenger_konto'] ?? ''));
            $name = trim((string) ($t['empfaenger_name'] ?? ''));
            $party = $request->request->getBoolean('rule_party') && ('' !== $iban || '' !== $name);
            $ruleAmount = $request->request->getBoolean('rule_amount') ? $total : null;
            $rulePurpose = (string) self::str($request->request->get('rule_purpose'), 200);
            if ($party || null !== $ruleAmount || '' !== $rulePurpose) {
                $field = $party ? ('' !== $iban ? 'iban' : 'name') : 'any';
                $pattern = $party ? ('' !== $iban ? $iban : mb_substr($name, 0, 200)) : '';
                $categories->addRule($categoryId, $field, $pattern, $sign, $ruleAmount, $rulePurpose);
                $changed = $categorizer->run(true);
                $message = \sprintf('Gespeichert. Regel gemerkt%s.', $changed > 0 ? \sprintf(', %d weitere Umsätze zugeordnet', $changed) : '');
            }
        }

        if ('fragment' !== $request->headers->get('X-Banking-Request')) {
            $this->addFlash('success', $message);

            return $this->redirectToRoute('app_transaction_detail', ['id' => $id]);
        }

        return $this->renderDetail($hibiscus->transaction($id) ?? $t, $request, $categories, $message);
    }

    /** @param array<string, mixed> $t */
    private function renderDetail(array $t, Request $request, CategoryRepository $categories, ?string $message = null, int $status = 200): Response
    {
        $id = (int) $t['id'];
        $all = $categories->all();
        $partial = 'fragment' === $request->headers->get('X-Banking-Request');
        $response = $this->render($partial ? 'transactions/_detail.html.twig' : 'transactions/detail.html.twig', [
            't' => $t,
            'meta' => $categories->metaFor([$id])[$id] ?? null,
            'splits' => $categories->splits($id),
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
