<?php

declare(strict_types=1);

namespace App\Controller;

use App\Hibiscus\HibiscusReader;
use App\Hibiscus\TransactionQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TransactionController extends AbstractController
{
    #[Route('/umsaetze', name: 'app_transactions', methods: ['GET'])]
    public function index(Request $request, HibiscusReader $hibiscus): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }

        $query = new TransactionQuery(
            search: self::str($request->query->get('q'), 100),
            accountId: ($id = (int) $request->query->get('konto')) > 0 ? $id : null,
            from: self::date($request->query->get('von')),
            to: self::date($request->query->get('bis')),
            direction: \in_array($request->query->get('richtung'), ['in', 'out'], true) ? (string) $request->query->get('richtung') : null,
            page: max(1, min(100000, (int) $request->query->get('seite', '1'))),
        );

        return $this->render('transactions/index.html.twig', [
            'query' => $query,
            'result' => $hibiscus->searchTransactions($query),
            'accounts' => $hibiscus->accounts(),
        ]);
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
