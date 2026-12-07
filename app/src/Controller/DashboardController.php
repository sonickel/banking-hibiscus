<?php

declare(strict_types=1);

namespace App\Controller;

use App\BankMode\BankModeService;
use App\Hibiscus\HibiscusReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function index(HibiscusReader $hibiscus, BankModeService $bankMode): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->render('dashboard/unavailable.html.twig', ['mode' => $bankMode->current()]);
        }

        $accounts = $hibiscus->accounts();
        $total = 0.0;
        foreach ($accounts as $account) {
            if ('EUR' === ($account['waehrung'] ?? 'EUR')) {
                $total += (float) $account['saldo'];
            }
        }

        $sync = $hibiscus->lastSyncByAccount();

        return $this->render('dashboard/index.html.twig', [
            'accounts' => $accounts,
            'total' => $total,
            'month' => $hibiscus->monthSummary(new \DateTimeImmutable()),
            'month_label' => self::MONTHS[(int) date('n') - 1],
            'latest' => $hibiscus->latestTransactions(8),
            'sync' => $sync,
            'mode' => $bankMode->current(),
            'syncStatus' => $bankMode->syncStatus(),
            'last_sync' => self::lastSync($sync),
        ]);
    }

    /** @param array<int, array{datum: string, ok: bool, kommentar: string}> $sync */
    private static function lastSync(array $sync): ?string
    {
        $dates = array_column($sync, 'datum');

        return [] === $dates ? null : max($dates);
    }
}
