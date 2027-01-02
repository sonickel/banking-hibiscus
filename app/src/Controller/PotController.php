<?php

declare(strict_types=1);

namespace App\Controller;

use App\Category\RuleMatcher;
use App\Hibiscus\HibiscusReader;
use App\Pot\PotLedger;
use App\Pot\PotRepository;
use App\Pot\PotRuleRunner;
use App\Pot\PotStatement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;

/** Töpfe: Geld für andere Personen oder für einen Zweck, mit eigenem Stand. Ändert nie etwas bei der Bank. */
#[Route('/toepfe')]
final class PotController extends AbstractController
{
    public function __construct(private readonly PotRepository $pots)
    {
    }

    #[Route('', name: 'app_pots', methods: ['GET'])]
    public function index(HibiscusReader $hibiscus, PotLedger $ledger): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('pots/index.html.twig', ['pots' => $ledger->pots()]);
    }

    #[Route('/neu', name: 'app_pot_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $name = self::text($request, 'name', 80);
        if (!$this->valid($request) || '' === $name) {
            return $this->fail('Bitte einen Namen für den Topf eingeben.');
        }
        $id = $this->pots->create($name, 'me' !== $request->request->get('owner'), self::text($request, 'note', 500) ?: null);

        return $this->redirectToRoute('app_pot', ['id' => $id]);
    }

    #[Route('/{id}', name: 'app_pot', requirements: ['id' => '\d{1,9}'], methods: ['GET'])]
    public function show(int $id, HibiscusReader $hibiscus, PotLedger $ledger): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }
        $pot = $ledger->pots()[$id] ?? throw $this->createNotFoundException();

        return $this->render('pots/show.html.twig', [
            'pot' => $pot,
            'rows' => array_reverse($ledger->rows($id)),
            'suggestions' => $ledger->linkSuggestions($id),
            'missing' => $ledger->missing($id),
            'rules' => $this->pots->rules($id),
            'fields' => CategoryController::FIELDS,
        ]);
    }

    #[Route('/{id}/auszug.pdf', name: 'app_pot_pdf', requirements: ['id' => '\d{1,9}'], methods: ['GET'])]
    public function statement(int $id, Request $request, HibiscusReader $hibiscus, PotLedger $ledger, PotStatement $statement): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }
        $pot = $this->pots->all()[$id] ?? throw $this->createNotFoundException();
        $from = self::date($request->query->get('von'));
        $to = self::date($request->query->get('bis'));
        if (null !== $from && null !== $to && $from > $to) {
            return $this->fail('Das Startdatum liegt nach dem Enddatum.', $id);
        }
        $rows = $ledger->rows($id);
        if (\count(PotStatement::period($rows, $from, $to)['rows']) > PotStatement::MAX_ROWS) {
            return $this->fail(\sprintf('Das sind mehr als %d Einträge. Bitte wähle einen kürzeren Zeitraum, zum Beispiel ein Jahr.', PotStatement::MAX_ROWS), $id);
        }
        $name = \sprintf('Auszug-%s-%s.pdf', (new AsciiSlugger('de'))->slug($pot['name'])->toString() ?: 'Topf', ($to ?? new \DateTimeImmutable())->format('Y-m-d'));
        $response = new Response($statement->pdf($pot, $rows, $from, $to, $request->query->getBoolean('zweck')), 200,
            ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private']);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name));

        return $response;
    }

    #[Route('/{id}/bearbeiten', name: 'app_pot_update', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function update(int $id, Request $request): Response
    {
        $name = self::text($request, 'name', 80);
        if (!$this->valid($request, $id) || '' === $name) {
            return $this->fail('Bitte einen Namen für den Topf eingeben.', $id);
        }
        $this->pots->update($id, $name, 'me' !== $request->request->get('owner'), self::text($request, 'note', 500) ?: null);

        return $this->done('Gespeichert.', $id);
    }

    #[Route('/{id}/archiv', name: 'app_pot_archive', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function archive(int $id, Request $request, PotLedger $ledger): Response
    {
        if (!$this->valid($request, $id)) {
            return $this->fail('Sitzung abgelaufen, bitte noch einmal.', $id);
        }
        $archive = !$this->pots->all()[$id]['archived'];
        if ($archive && abs($ledger->pots()[$id]['balance']) >= 0.005) {
            return $this->fail('Archivieren geht erst, wenn der Stand 0,00 € ist.', $id);
        }
        $this->pots->setArchived($id, $archive);

        return $this->done($archive ? 'Topf archiviert.' : 'Topf ist wieder aktiv.', $id);
    }

    #[Route('/{id}/loeschen', name: 'app_pot_delete', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        if (!$this->valid($request, $id)) {
            return $this->fail('Sitzung abgelaufen, bitte noch einmal.', $id);
        }
        $this->pots->delete($id);

        return $this->done('Topf gelöscht.');
    }

    #[Route('/{id}/eintrag', name: 'app_pot_entry', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function addEntry(int $id, Request $request): Response
    {
        $text = self::text($request, 'text', 200);
        $amount = TransactionController::parseAmount($request->request->get('amount'));
        $date = self::date($request->request->get('date'));
        if (!$this->valid($request, $id) || '' === $text || null === $amount || $amount < 0.005 || $amount > 9999999 || null === $date) {
            return $this->fail('Bitte Datum, Betrag (ohne Vorzeichen) und Text angeben.', $id);
        }
        $this->pots->addEntry($id, $date, 'out' === $request->request->get('direction') ? -$amount : $amount, $text);

        return $this->done('Eingetragen.', $id);
    }

    #[Route('/{id}/eintrag/{entry}/loeschen', name: 'app_pot_entry_delete', requirements: ['id' => '\d{1,9}', 'entry' => '\d{1,9}'], methods: ['POST'])]
    public function deleteEntry(int $id, int $entry, Request $request): Response
    {
        if (!$this->valid($request, $id)) {
            return $this->fail('Sitzung abgelaufen, bitte noch einmal.', $id);
        }
        $this->pots->deleteEntry($id, $entry);

        return $this->done('Eintrag gelöscht.', $id);
    }

    #[Route('/{id}/eintrag/{entry}/verknuepfen', name: 'app_pot_entry_link', requirements: ['id' => '\d{1,9}', 'entry' => '\d{1,9}'], methods: ['POST'])]
    public function link(int $id, int $entry, Request $request, PotLedger $ledger): Response
    {
        if (!$this->valid($request, $id)) {
            return $this->fail('Sitzung abgelaufen, bitte noch einmal.', $id);
        }
        if ('loesen' === $request->request->get('action')) {
            $this->pots->unlink($id, $entry);

            return $this->done('Verknüpfung gelöst. Der Eintrag zählt wieder zusätzlich zur Buchung.', $id);
        }
        // Nur was die App selbst vorgeschlagen hat, damit Betrag und Datum sicher passen
        $tx = $ledger->linkSuggestions($id)[$entry] ?? null;
        if (null === $tx || $tx['id'] !== (int) $request->request->get('umsatz')) {
            return $this->fail('Diese Buchung passt nicht mehr zum Eintrag.', $id);
        }
        $this->pots->link($id, $entry, $tx['id']);

        return $this->done('Verknüpft. Gezählt wird nur noch die Bankbuchung.', $id);
    }

    #[Route('/{id}/regel', name: 'app_pot_rule', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function addRule(int $id, Request $request, PotRuleRunner $runner): Response
    {
        $field = (string) $request->request->get('field');
        $pattern = self::text($request, 'pattern', 200);
        $amount = TransactionController::parseAmount($request->request->get('amount'));
        $purpose = self::text($request, 'purpose', 200);
        $from = self::date($request->request->get('valid_from'));
        if (!$this->valid($request, $id) || !isset(CategoryController::FIELDS[$field]) || ('' === $pattern && null === $amount && '' === $purpose) || null === $from) {
            return $this->fail('Bitte mindestens eine Bedingung (Suchbegriff, Betrag oder Zweck) und das Startdatum angeben.', $id);
        }
        $this->pots->addRule($id, $field, 'iban' === $field ? RuleMatcher::normalizeIban($pattern) : $pattern,
            max(-1, min(1, $request->request->getInt('direction'))), $amount, $purpose, $from);
        $changed = $runner->run(true);

        return $this->done(\sprintf('Regel gespeichert, %d %s zugeordnet.', $changed, 1 === $changed ? 'Buchung' : 'Buchungen'), $id);
    }

    #[Route('/{id}/regel/{rule}/entfernen', name: 'app_pot_rule_remove', requirements: ['id' => '\d{1,9}', 'rule' => '\d{1,9}'], methods: ['POST'])]
    public function removeRule(int $id, int $rule, Request $request, PotRuleRunner $runner): Response
    {
        if (!$this->valid($request, $id)) {
            return $this->fail('Sitzung abgelaufen, bitte noch einmal.', $id);
        }
        $keep = 'beenden' === $request->request->get('action');
        $this->pots->removeRule($id, $rule, $keep);
        $runner->run(true);

        return $this->done($keep ? 'Regel beendet. Die bisherigen Buchungen bleiben im Topf.' : 'Regel gelöscht, ihre Buchungen sind nicht mehr im Topf.', $id);
    }

    private function valid(Request $request, ?int $id = null): bool
    {
        if (null !== $id && !isset($this->pots->all()[$id])) {
            throw $this->createNotFoundException();
        }

        return $this->isCsrfTokenValid('pot', (string) $request->request->get('_csrf_token'));
    }

    private function fail(string $message, ?int $id = null): Response
    {
        $this->addFlash('error', $message);

        return null === $id ? $this->redirectToRoute('app_pots') : $this->redirectToRoute('app_pot', ['id' => $id]);
    }

    private function done(string $message, ?int $id = null): Response
    {
        $this->addFlash('success', $message);

        return null === $id ? $this->redirectToRoute('app_pots') : $this->redirectToRoute('app_pot', ['id' => $id]);
    }

    private static function text(Request $request, string $key, int $max): string
    {
        return mb_substr(trim((string) $request->request->get($key)), 0, $max);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        // "2026-02-31" würde sonst still zum 3. März
        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
