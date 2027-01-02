<?php

declare(strict_types=1);

namespace App\Controller;

use App\BankMode\BankModeService;
use App\Account\AccountNameRepository;
use App\Hibiscus\HibiscusReader;
use App\Loan\BausparOverview;
use App\Loan\LoanOverview;
use App\Pot\PotLedger;
use App\Sync\SyncSnapshot;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function index(HibiscusReader $hibiscus, BankModeService $bankMode, LoanOverview $loans, SyncSnapshot $snapshot, BausparOverview $bauspar, PotLedger $ledger): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->render('dashboard/unavailable.html.twig', ['mode' => $bankMode->current()]);
        }

        // Darlehenskonten zeigt die Übersicht als Kredite, nicht im Gesamtsaldo
        $loanData = $loans->build();
        $loanKonten = array_filter(array_map(static fn (array $l) => $l['loan']['konto_id'], $loanData['loans']));
        $isLoan = static fn (array $a) => \in_array((int) $a['id'], array_map('intval', $loanKonten), true)
            || ((int) ($a['acctype'] ?? 0) >= 40 && (int) $a['acctype'] < 50);
        $accounts = array_values(array_filter($hibiscus->accounts(), static fn (array $a) => !$isLoan($a)));
        $total = 0.0;
        foreach ($accounts as $account) {
            if ('EUR' === ($account['waehrung'] ?? 'EUR')) {
                $total += (float) $account['saldo'];
            }
        }

        $sync = $hibiscus->lastSyncByAccount();

        // Geld anderer Personen ist weder mein Saldo noch meine Ein- oder Ausgabe
        $pots = $ledger->pots();
        $now = new \DateTimeImmutable();
        $month = $hibiscus->monthSummary($now);
        $foreign = $ledger->foreignFlows($now->modify('first day of this month'), $now->modify('last day of this month'));
        $month['income'] -= $foreign['income'];
        $month['expense'] -= $foreign['expense'];

        return $this->render('dashboard/index.html.twig', [
            'accounts' => $accounts,
            'loans' => $loanData,
            'bauspar' => $bauspar->build(),
            'total' => $total,
            'pots' => array_filter($pots, static fn (array $p) => !$p['archived'] || abs($p['balance']) >= 0.005),
            'money' => PotLedger::summary($total, $pots),
            'month' => $month,
            'month_foreign' => 0.0 !== $foreign['income'] || 0.0 !== $foreign['expense'],
            'month_label' => self::MONTHS[(int) date('n') - 1],
            'latest' => $hibiscus->latestTransactions(8),
            'sync' => $sync,
            'mode' => $bankMode->current(),
            'syncStatus' => $bankMode->syncStatus(),
            'last_sync' => self::lastSync($sync),
            'changes' => $snapshot->changes(),
        ]);
    }

    /** Eigene Kontonamen speichern (leer = Name aus Hibiscus). */
    #[Route('/konten/namen', name: 'app_account_names', methods: ['POST'])]
    public function names(Request $request, HibiscusReader $hibiscus, AccountNameRepository $names): Response
    {
        if (!$this->isCsrfTokenValid('account_names', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Sitzung abgelaufen, bitte noch einmal.');

            return $this->redirectToRoute('app_dashboard');
        }
        $ids = array_map(static fn (array $a) => (int) $a['id'], $hibiscus->accounts());
        foreach ($request->request->all('names') as $id => $name) {
            if (!\in_array((int) $id, $ids, true) || !\is_string($name)) {
                continue;
            }
            $names->set((int) $id, mb_substr(trim($name), 0, 80));
        }
        $this->addFlash('success', 'Kontonamen gespeichert.');

        return $this->redirectToRoute('app_dashboard');
    }

    /** @param array<int, array{datum: string, ok: bool, kommentar: string}> $sync */
    private static function lastSync(array $sync): ?string
    {
        $dates = array_column($sync, 'datum');

        return [] === $dates ? null : max($dates);
    }
}
