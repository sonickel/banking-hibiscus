<?php

declare(strict_types=1);

namespace App\Controller;

use App\Analysis\SpendingBreakdown;
use App\Category\Categorizer;
use App\Category\CategoryRepository;
use App\Hibiscus\HibiscusReader;
use App\Hibiscus\Period;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Auswertung: wofür das Geld ausgegeben wird, nach Ober- und Unterkategorien. */
final class AnalysisController extends AbstractController
{
    #[Route('/auswertung', name: 'app_analysis', methods: ['GET'])]
    public function index(Request $request, SpendingBreakdown $breakdown, CategoryRepository $categories, Categorizer $categorizer, HibiscusReader $hibiscus): Response
    {
        if (!$hibiscus->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }
        $categorizer->run();

        $period = (string) $request->query->get('zeitraum', '12-monate');
        if (!Period::isValid($period) || Period::CUSTOM === $period || str_starts_with($period, 'naechst')) {
            $period = '12-monate';
        }
        [$from, $to] = Period::range($period, new \DateTimeImmutable('today'));

        $all = $categories->all();
        $group = (int) $request->query->get('gruppe');
        $group = isset($all[$group]) && null === $all[$group]['parent_id'] ? $group : null;

        $data = $breakdown->build($from, $to, $group);

        return $this->render('analysis/index.html.twig', $data + [
            'paths' => SpendingBreakdown::donutPaths($data['slices']),
            'period' => $period,
            'periods' => array_filter(Period::CHOICES, static fn (string $k) => Period::CUSTOM !== $k && !str_starts_with($k, 'naechst'), ARRAY_FILTER_USE_KEY),
            'from' => $from,
            'to' => $to,
            'group' => null !== $group ? $all[$group] : null,
        ]);
    }
}
