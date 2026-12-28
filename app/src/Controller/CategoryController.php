<?php

declare(strict_types=1);

namespace App\Controller;

use App\Category\Categorizer;
use App\Category\CategoryRepository;
use App\Category\RuleMatcher;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Kategorien und Regeln verwalten (nur App-Schema). */
final class CategoryController extends AbstractController
{
    private const FIELDS = ['any' => 'Empfänger oder Zweck enthält', 'name' => 'Empfänger enthält', 'purpose' => 'Verwendungszweck enthält', 'iban' => 'IBAN ist'];

    #[Route('/kategorien', name: 'app_categories', methods: ['GET'])]
    public function index(CategoryRepository $categories, Categorizer $categorizer, Connection $connection): Response
    {
        $categorizer->run();
        $counts = [];
        foreach ($connection->fetchAllAssociative('SELECT category_id, COUNT(*) AS n FROM tx_meta WHERE category_id IS NOT NULL GROUP BY category_id') as $r) {
            $counts[(int) $r['category_id']] = (int) $r['n'];
        }
        $rules = $categories->rules();

        return $this->render('categories/index.html.twig', [
            'tree' => $categories->tree(),
            'categories' => $categories->all(),
            'counts' => $counts,
            'own_rules' => array_values(array_filter($rules, static fn (array $r) => !$r['builtin'])),
            'builtin_rules' => array_values(array_filter($rules, static fn (array $r) => (bool) $r['builtin'])),
            'fields' => self::FIELDS,
            'uncategorized' => (int) $connection->fetchOne('SELECT COUNT(*) FROM tx_meta WHERE category_id IS NULL'),
        ]);
    }

    #[Route('/kategorien/neu', name: 'app_category_create', methods: ['POST'])]
    public function create(Request $request, CategoryRepository $categories): Response
    {
        // Aus dem Kategorie-Feld per fetch: Antwort als JSON statt Weiterleitung
        $json = 'json' === $request->query->get('format');
        $fail = function (string $msg, int $code) use ($json): Response {
            if ($json) {
                return $this->json(['error' => $msg], $code);
            }
            $this->addFlash('error', $msg);

            return $this->redirectToRoute('app_categories');
        };
        if (!$this->isCsrfTokenValid('category', (string) $request->request->get('_csrf_token'))) {
            return $fail('Sitzung abgelaufen, bitte noch einmal.', 403);
        }
        $name = trim((string) $request->request->get('name'));
        $parent = (string) $request->request->get('parent', '');
        if ('' === $name || mb_strlen($name) > 80) {
            return $fail('Bitte einen Namen mit höchstens 80 Zeichen eingeben.', 422);
        }
        $all = $categories->all();
        $parentId = ctype_digit($parent) && isset($all[(int) $parent]) && null === $all[(int) $parent]['parent_id'] ? (int) $parent : null;
        $id = $categories->createCategory($name, $parentId);
        if ($json) {
            return $this->json(['id' => $id, 'name' => $name, 'parent' => $parentId]);
        }
        $this->addFlash('success', \sprintf('Kategorie „%s“ angelegt.', $name));

        return $this->redirectToRoute('app_categories');
    }

    #[Route('/kategorien/regel', name: 'app_rule_create', methods: ['POST'])]
    public function createRule(Request $request, CategoryRepository $categories, Categorizer $categorizer): Response
    {
        if (!$this->isCsrfTokenValid('rule', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Sitzung abgelaufen, bitte noch einmal.');

            return $this->redirectToRoute('app_categories');
        }
        $field = (string) $request->request->get('field');
        $pattern = trim((string) $request->request->get('pattern'));
        $category = (string) $request->request->get('category');
        $direction = (int) $request->request->get('direction', 0);
        $amount = TransactionController::parseAmount((string) $request->request->get('amount'));
        $purpose = mb_substr(trim((string) $request->request->get('purpose')), 0, 200);
        if (!isset(self::FIELDS[$field]) || ('' === $pattern && null === $amount && '' === $purpose) || mb_strlen($pattern) > 200 || !ctype_digit($category) || !$categories->exists((int) $category)) {
            $this->addFlash('error', 'Bitte eine Kategorie und mindestens eine Bedingung angeben (Suchbegriff, Betrag oder Zweck).');

            return $this->redirectToRoute('app_categories');
        }
        if ('iban' === $field) {
            $pattern = RuleMatcher::normalizeIban($pattern);
        }
        $categories->addRule((int) $category, $field, $pattern, max(-1, min(1, $direction)), $amount, $purpose);
        $changed = $categorizer->run(true);
        $this->addFlash('success', \sprintf('Regel gespeichert, %d Umsätze neu zugeordnet.', $changed));

        return $this->redirectToRoute('app_categories');
    }

    #[Route('/kategorien/regel/{id}/loeschen', name: 'app_rule_delete', requirements: ['id' => '\d{1,10}'], methods: ['POST'])]
    public function deleteRule(int $id, Request $request, CategoryRepository $categories, Categorizer $categorizer): Response
    {
        if ($this->isCsrfTokenValid('rule-delete'.$id, (string) $request->request->get('_csrf_token'))) {
            $categories->deleteRule($id);
            $changed = $categorizer->run(true);
            $this->addFlash('success', \sprintf('Regel gelöscht, %d Umsätze neu zugeordnet.', $changed));
        }

        return $this->redirectToRoute('app_categories');
    }
}
