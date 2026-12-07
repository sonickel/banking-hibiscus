<?php

declare(strict_types=1);

namespace App\Controller;

use App\Forecast\ForecastBuilder;
use App\Forecast\ForecastRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Prognose der nächsten 12 Monate, wiederkehrende Zahlungen, Abos und geplante Einträge. */
final class ForecastController extends AbstractController
{
    #[Route('/prognose', name: 'app_forecast', methods: ['GET'])]
    public function index(ForecastBuilder $builder): Response
    {
        if (!$builder->isAvailable()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('forecast/index.html.twig', $builder->build() + ['repeats' => ForecastRepository::REPEATS]);
    }

    #[Route('/prognose/serie', name: 'app_forecast_series', methods: ['POST'])]
    public function series(Request $request, ForecastRepository $repo): Response
    {
        $key = (string) $request->request->get('key');
        $status = (string) $request->request->get('status');
        if ($this->isCsrfTokenValid('forecast', (string) $request->request->get('_csrf_token')) && '' !== $key && mb_strlen($key) <= 191) {
            $repo->setState($key, \in_array($status, ['confirmed', 'ignored'], true) ? $status : null);
        }

        return $this->redirect($this->generateUrl('app_forecast').'#serien');
    }

    #[Route('/prognose/geplant', name: 'app_forecast_planned', methods: ['POST'])]
    public function planned(Request $request, ForecastRepository $repo): Response
    {
        if (!$this->isCsrfTokenValid('forecast', (string) $request->request->get('_csrf_token'))) {
            $this->addFlash('error', 'Sitzung abgelaufen, bitte noch einmal.');

            return $this->redirectToRoute('app_forecast');
        }
        $in = $request->request;
        $name = mb_substr(trim((string) $in->get('name')), 0, 80);
        $amount = LoanController::number((string) $in->get('amount'));
        $repeat = (string) $in->get('repeat');
        $next = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $in->get('next_date')) ?: null;
        $end = '' === (string) $in->get('end_date') ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $in->get('end_date')) ?: null);
        if ('' === $name || null === $amount || 0.0 === $amount || !isset(ForecastRepository::REPEATS[$repeat]) || null === $next) {
            $this->addFlash('error', 'Bitte Name, Betrag, Rhythmus und Datum angeben.');

            return $this->redirect($this->generateUrl('app_forecast').'#geplant');
        }
        $sign = 'out' === $in->get('direction') ? -1 : 1;
        $repo->addPlanned($name, $sign * abs($amount), $repeat, $next, $end);
        $this->addFlash('success', \sprintf('„%s“ eingeplant.', $name));

        return $this->redirect($this->generateUrl('app_forecast').'#geplant');
    }

    #[Route('/prognose/geplant/{id}/loeschen', name: 'app_forecast_planned_delete', requirements: ['id' => '\d{1,10}'], methods: ['POST'])]
    public function deletePlanned(int $id, Request $request, ForecastRepository $repo): Response
    {
        if ($this->isCsrfTokenValid('forecast', (string) $request->request->get('_csrf_token'))) {
            $repo->deletePlanned($id);
        }

        return $this->redirect($this->generateUrl('app_forecast').'#geplant');
    }
}
