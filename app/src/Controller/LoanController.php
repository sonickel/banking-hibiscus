<?php

declare(strict_types=1);

namespace App\Controller;

use App\Hibiscus\HibiscusReader;
use App\Loan\LoanOverview;
use App\Loan\BausparCalculator;
use App\Loan\BausparRepository;
use App\Loan\LoanDetector;
use App\Loan\LoanRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Kredite: Basisdaten eingeben, Restschuld und Tilgungsplan ansehen. */
final class LoanController extends AbstractController
{
    #[Route('/kredite', name: 'app_loans', methods: ['GET'])]
    public function index(LoanOverview $overview, BausparRepository $bauspar, HibiscusReader $hibiscus): Response
    {
        $today = new \DateTimeImmutable('today');
        $contracts = array_map(static fn (array $c) => BausparCalculator::evaluate($c,
            $hibiscus->isAvailable() ? $hibiscus->debitsMatching((string) $c['match_text'], (new \DateTimeImmutable((string) $c['balance_date']))->modify('-13 months')->format('Y-m-d')) : [], $today), $bauspar->all());

        return $this->render('loans/index.html.twig', $overview->build() + ['bauspar' => $contracts]);
    }

    #[Route('/kredite/neu', name: 'app_loan_new', methods: ['GET', 'POST'])]
    #[Route('/kredite/{id}/bearbeiten', name: 'app_loan_edit', requirements: ['id' => '\d{1,10}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, LoanRepository $loans, HibiscusReader $hibiscus, ?int $id = null): Response
    {
        $loan = null !== $id ? $loans->find($id) : null;
        if (null !== $id && null === $loan) {
            throw $this->createNotFoundException();
        }
        $accounts = $hibiscus->isAvailable() ? $hibiscus->accounts() : [];
        $accountIds = array_map(static fn (array $a) => (int) $a['id'], $accounts);

        // Vorbelegung aus einem erkannten Darlehenskonto
        if (null !== $loan) {
            // Aus der Datenbank kommt "0.950"; im Formular deutsch anzeigen, sonst liest number() den Punkt als Tausendertrenner
            foreach (['principal' => 2, 'interest_rate' => 3, 'monthly_rate' => 2, 'planned_extra' => 2] as $key => $dec) {
                if (null !== ($loan[$key] ?? null) && '' !== (string) $loan[$key]) {
                    $loan[$key] = number_format((float) $loan[$key], $dec, ',', '.');
                }
            }
        }
        $values = $loan ?? ['name' => '', 'konto_id' => null, 'principal' => '', 'interest_rate' => '', 'monthly_rate' => '', 'start_date' => '', 'fixed_until' => '', 'planned_extra' => '', 'planned_extra_month' => 7, 'note' => ''];
        if (null === $loan && ctype_digit((string) $request->query->get('konto')) && \in_array((int) $request->query->get('konto'), $accountIds, true)) {
            $values['konto_id'] = (int) $request->query->get('konto');
            foreach ($accounts as $a) {
                if ((int) $a['id'] === $values['konto_id']) {
                    $values['name'] = (string) ($a['bezeichnung'] ?: $a['name']);
                }
            }
        }

        // Eckdaten aus den Buchungen des Darlehenskontos erkennen
        $detected = null;
        if (null !== $values['konto_id'] && '' !== (string) $values['konto_id'] && $hibiscus->isAvailable()) {
            $detected = LoanDetector::detect($hibiscus->bookingsOnAccount((int) $values['konto_id']));
            $take = null === $loan || $request->query->getBoolean('uebernehmen');
            $fill = ['principal' => [$detected['principal'], 2], 'monthly_rate' => [$detected['monthly_rate'], 2]];
            foreach ($fill as $key => [$v, $dec]) {
                if (null !== $v && ($take || '' === (string) $values[$key])) {
                    $values[$key] = number_format($v, $dec, ',', '.');
                }
            }
            if (null !== $detected['start_date'] && ($take || '' === (string) $values['start_date'])) {
                $values['start_date'] = $detected['start_date'];
            }
        }

        $errors = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('loan', (string) $request->request->get('_csrf_token'))) {
                $errors[] = 'Sitzung abgelaufen, bitte noch einmal speichern.';
            }
            $in = $request->request;
            $values = [
                'name' => mb_substr(trim((string) $in->get('name')), 0, 80),
                'konto_id' => ctype_digit((string) $in->get('konto_id')) && \in_array((int) $in->get('konto_id'), $accountIds, true) ? (int) $in->get('konto_id') : null,
                'principal' => (string) $in->get('principal'),
                'interest_rate' => (string) $in->get('interest_rate'),
                'monthly_rate' => (string) $in->get('monthly_rate'),
                'start_date' => (string) $in->get('start_date'),
                'fixed_until' => (string) $in->get('fixed_until'),
                'planned_extra' => trim((string) $in->get('planned_extra')),
                'planned_extra_month' => max(1, min(12, (int) $in->get('planned_extra_month', 7))),
                'note' => mb_substr(trim((string) $in->get('note')), 0, 2000),
            ];
            $principal = self::number($values['principal']);
            $rate = self::number($values['interest_rate']);
            $payment = self::number($values['monthly_rate']);
            $start = self::date($values['start_date']);
            $fixed = '' === $values['fixed_until'] ? null : self::date($values['fixed_until']);
            if ('' === $values['name']) {
                $errors[] = 'Bitte einen Namen angeben.';
            }
            if (null === $principal || $principal <= 0) {
                $errors[] = 'Kreditbetrag fehlt oder ist ungültig.';
            }
            if (null === $rate || $rate < 0 || $rate > 30) {
                $errors[] = 'Sollzins in Prozent angeben, z. B. 3,45.';
            }
            if (null === $payment || $payment <= 0) {
                $errors[] = 'Monatliche Rate fehlt oder ist ungültig.';
            }
            if (null === $start) {
                $errors[] = 'Auszahlungsdatum fehlt.';
            }
            if ('' !== $values['fixed_until'] && null === $fixed) {
                $errors[] = 'Ende der Zinsbindung ist kein gültiges Datum.';
            }
            $extra = '' === $values['planned_extra'] ? null : self::number($values['planned_extra']);
            if ('' !== $values['planned_extra'] && (null === $extra || $extra < 0)) {
                $errors[] = 'Geplante Sondertilgung ist kein gültiger Betrag.';
            }
            if ([] === $errors) {
                $loans->save($loan ? (int) $loan['id'] : null, [
                    'konto_id' => $values['konto_id'],
                    'name' => $values['name'],
                    'principal' => number_format((float) $principal, 2, '.', ''),
                    'interest_rate' => number_format((float) $rate, 3, '.', ''),
                    'monthly_rate' => number_format((float) $payment, 2, '.', ''),
                    'start_date' => $start->format('Y-m-d'),
                    'fixed_until' => $fixed?->format('Y-m-d'),
                    'planned_extra' => null === $extra || $extra <= 0 ? null : number_format($extra, 2, '.', ''),
                    'planned_extra_month' => $values['planned_extra_month'],
                    'note' => '' === $values['note'] ? null : $values['note'],
                ]);
                $this->addFlash('success', \sprintf('Kredit „%s“ gespeichert.', $values['name']));

                return $this->redirectToRoute('app_loans');
            }
        }

        return $this->render('loans/edit.html.twig', [
            'loan' => $loan,
            'values' => $values,
            'detected' => $detected,
            'accounts' => $accounts,
            'errors' => $errors,
        ], new Response(status: [] === $errors ? 200 : 422));
    }

    #[Route('/kredite/{id}/loeschen', name: 'app_loan_delete', requirements: ['id' => '\d{1,10}'], methods: ['POST'])]
    public function delete(int $id, Request $request, LoanRepository $loans): Response
    {
        if ($this->isCsrfTokenValid('loan-delete'.$id, (string) $request->request->get('_csrf_token'))) {
            $loans->delete($id);
            $this->addFlash('success', 'Kredit entfernt. Die Buchungen bleiben unverändert.');
        }

        return $this->redirectToRoute('app_loans');
    }

    /** "84.312,55", "84312.55", "3,45" → float; sonst null */
    public static function number(string $value): ?float
    {
        $v = str_replace([' ', '€', '%'], '', trim($value));
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $v) || str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }

        return is_numeric($v) ? (float) $v : null;
    }

    private static function date(string $value): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: null;
    }
}
