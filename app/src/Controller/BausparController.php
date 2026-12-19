<?php

declare(strict_types=1);

namespace App\Controller;

use App\Loan\BausparRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Bausparverträge manuell pflegen (FinTS liefert sie nicht). */
final class BausparController extends AbstractController
{
    #[Route('/bausparen/neu', name: 'app_bauspar_new', methods: ['GET', 'POST'])]
    #[Route('/bausparen/{id}/bearbeiten', name: 'app_bauspar_edit', requirements: ['id' => '\d{1,10}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, BausparRepository $repo, ?int $id = null): Response
    {
        $row = null !== $id ? $repo->find($id) : null;
        if (null !== $id && null === $row) {
            throw $this->createNotFoundException();
        }
        $values = ['name' => 'LBS Bausparvertrag', 'target_sum' => '', 'balance' => '', 'balance_date' => (new \DateTimeImmutable())->format('Y-m-d'),
            'match_text' => 'LBS', 'min_pct' => '40', 'annual_fee' => '', 'note' => ''];
        if (null !== $row) {
            foreach ($values as $k => $_) {
                $values[$k] = (string) ($row[$k] ?? '');
            }
            foreach (['target_sum', 'balance', 'annual_fee', 'min_pct'] as $k) {
                if ('' !== $values[$k]) {
                    $values[$k] = number_format((float) $values[$k], 2, ',', '.');
                }
            }
        }

        $errors = [];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('bauspar', (string) $request->request->get('_csrf_token'))) {
                $errors[] = 'Sitzung abgelaufen, bitte noch einmal speichern.';
            }
            foreach ($values as $k => $_) {
                $values[$k] = trim((string) $request->request->get($k, ''));
            }
            $sum = LoanController::number($values['target_sum']);
            $bal = LoanController::number($values['balance']);
            $min = LoanController::number($values['min_pct']);
            $fee = '' === $values['annual_fee'] ? null : LoanController::number($values['annual_fee']);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $values['balance_date']) ?: null;
            if ('' === $values['name'] || mb_strlen($values['name']) > 80) { $errors[] = 'Bitte einen Namen angeben.'; }
            if (null === $sum || $sum <= 0) { $errors[] = 'Bausparsumme fehlt.'; }
            if (null === $bal || $bal < 0) { $errors[] = 'Guthaben fehlt.'; }
            if (null === $date) { $errors[] = 'Stichtag fehlt.'; }
            if (null === $min || $min <= 0 || $min > 100) { $errors[] = 'Mindestguthaben in % zwischen 1 und 100.'; }
            if ('' !== $values['annual_fee'] && null === $fee) { $errors[] = 'Jahresentgelt ist keine Zahl.'; }
            if ('' === $values['match_text'] || mb_strlen($values['match_text']) > 100) { $errors[] = 'Suchtext für die Sparraten fehlt.'; }
            if ([] === $errors) {
                $repo->save($id, [
                    'name' => $values['name'], 'target_sum' => number_format($sum, 2, '.', ''), 'balance' => number_format($bal, 2, '.', ''),
                    'balance_date' => $date->format('Y-m-d'), 'match_text' => $values['match_text'], 'min_pct' => number_format($min, 2, '.', ''),
                    'annual_fee' => null === $fee ? null : number_format($fee, 2, '.', ''), 'note' => '' === $values['note'] ? null : mb_substr($values['note'], 0, 2000),
                ]);
                $this->addFlash('success', \sprintf('„%s“ gespeichert.', $values['name']));

                return $this->redirectToRoute('app_loans');
            }
        }

        return $this->render('loans/bauspar_edit.html.twig', ['row' => $row, 'values' => $values, 'errors' => $errors]);
    }

    #[Route('/bausparen/{id}/loeschen', name: 'app_bauspar_delete', requirements: ['id' => '\d{1,10}'], methods: ['POST'])]
    public function delete(int $id, Request $request, BausparRepository $repo): Response
    {
        if ($this->isCsrfTokenValid('bauspar-del-'.$id, (string) $request->request->get('_csrf_token'))) {
            $repo->delete($id);
        }

        return $this->redirectToRoute('app_loans');
    }
}
