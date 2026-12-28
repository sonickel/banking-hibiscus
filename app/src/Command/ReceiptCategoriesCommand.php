<?php

declare(strict_types=1);

namespace App\Command;

use App\Receipt\ReceiptIngest;
use App\Receipt\ReceiptRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Setzt für alle verknüpften Belege die Kategorie aus den Artikeln (z. B. nach einem Update). */
#[AsCommand('app:belege-kategorien', 'Kategorie aus den Artikeln für alle verknüpften Belege setzen')]
final class ReceiptCategoriesCommand
{
    public function __invoke(OutputInterface $output, ReceiptRepository $receipts, ReceiptIngest $ingest): int
    {
        $count = 0;
        foreach ($receipts->byStatus(ReceiptRepository::LINKED, 100000) as $r) {
            $ingest->applyCategory($r['umsatz_id'], ReceiptRepository::LINKED, $r['items']);
            ++$count;
        }
        $output->writeln(\sprintf('%d Belege geprüft. Von Hand gesetzte Kategorien sind unverändert.', $count));

        return Command::SUCCESS;
    }
}
