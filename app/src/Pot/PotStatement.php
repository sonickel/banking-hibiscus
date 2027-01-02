<?php

declare(strict_types=1);

namespace App\Pot;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/** Auszug eines Topfs als PDF, zum Weitergeben an die Person, der das Geld gehört. */
final class PotStatement
{
    /** Mehr Zeilen auf einmal bräuchten zu viel Speicher (1000 Zeilen etwa 310 MB, 600 Zeilen unter 256 MB). */
    public const MAX_ROWS = 600;

    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.cache_dir%/dompdf')] private readonly string $cacheDir,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows aus PotLedger::rows(), älteste zuerst
     *
     * @return array{rows: list<array<string, mixed>>, opening: float, income: float, expense: float, closing: float}
     */
    public static function period(array $rows, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): array
    {
        $in = [];
        $opening = $income = $expense = 0;
        foreach ($rows as $r) {
            $cents = (int) round($r['amount'] * 100);
            if (null !== $from && $r['date'] < $from->format('Y-m-d')) {
                $opening += $cents;
            } elseif (null === $to || $r['date'] <= $to->format('Y-m-d')) {
                $cents > 0 ? $income += $cents : $expense += $cents;
                $in[] = $r;
            }
        }

        return ['rows' => $in, 'opening' => $opening / 100.0, 'income' => $income / 100.0, 'expense' => $expense / 100.0,
            'closing' => ($opening + $income + $expense) / 100.0];
    }

    /**
     * @param array<string, mixed>       $pot
     * @param list<array<string, mixed>> $rows
     */
    public function pdf(array $pot, array $rows, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to, bool $withPurpose): string
    {
        ini_set('memory_limit', '256M'); // nur für diese Anfrage
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0770, true);
        }
        // Nichts nachladen und nichts ausführen: Im PDF stehen Texte, die von außen kommen (Verwendungszweck)
        $pdf = new Dompdf(new Options([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans', 'fontCache' => $this->cacheDir, 'tempDir' => sys_get_temp_dir(),
        ]));
        $pdf->loadHtml($this->twig->render('pots/statement.html.twig', self::period($rows, $from, $to) + [
            'pot' => $pot, 'from' => $from, 'to' => $to, 'with_purpose' => $withPurpose,
        ]));
        $pdf->setPaper('A4');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(500, 806, 'Seite {PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.4, 0.45, 0.5]);

        return (string) $pdf->output();
    }
}
