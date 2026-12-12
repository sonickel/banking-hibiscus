<?php

declare(strict_types=1);

namespace MailAgent\Command;

use MailAgent\Config;
use MailAgent\Services;
use MailAgent\Thunderbird\ProfileFinder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('run', 'Index aktualisieren, Buchungen ohne Beleg holen, passende Mails auswerten und senden')]
final class RunCommand extends Command
{
    public function __construct(private readonly Config $config, private readonly Services $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur anzeigen, nichts an den Server senden')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Höchstens so viele Mails auswerten')
            ->addOption('no-ai', null, InputOption::VALUE_NONE, 'Ohne Ollama, nur feste Parser')
            ->addOption('skip-index', null, InputOption::VALUE_NONE, 'Index nicht aktualisieren')
            ->addOption('resend-pdfs', null, InputOption::VALUE_NONE, 'PDFs aller schon gesendeten Belege noch einmal hochladen')
            ->addOption('refresh', null, InputOption::VALUE_NONE, 'Auch Buchungen mit Beleg neu auswerten (z. B. nach einem Update der Parser)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = fopen($this->config->stateDir.'/run.lock', 'c');
        if (false === $lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $output->writeln('Läuft bereits.');

            return Command::SUCCESS;
        }

        if (!$input->getOption('skip-index')) {
            $r = $this->services->indexer()->run(ProfileFinder::find($this->config->profile));
            $output->writeln(\sprintf('Index: %d neue Mails aufgenommen.', $r['added']));
        }
        $since = new \DateTimeImmutable('-'.$this->config->monthsBack.' months');
        $bookings = $this->services->server()->bookings($since, (bool) $input->getOption('refresh'));
        $llm = $input->getOption('no-ai') ? null : $this->services->llm();
        $output->writeln(\sprintf('%d Buchungen ohne Beleg seit %s. Auswertung %s.', \count($bookings), $since->format('d.m.Y'),
            null !== $llm ? 'mit '.$llm->model() : 'nur mit festen Parsern'));

        if ($input->getOption('resend-pdfs')) {
            $this->services->store()->markPdfsPending();
        }
        if (!$input->getOption('dry-run')) {
            $retried = $this->services->agent(null)->retryPdfs(static fn (string $line) => $output->writeln($line));
            if ($retried > 0) {
                $output->writeln(\sprintf('%d fehlende PDFs nachgereicht.', $retried));
            }
        }

        $limit = null !== $input->getOption('limit') ? max(1, (int) $input->getOption('limit')) : null;
        $stats = $this->services->agent($llm, (bool) $input->getOption('dry-run'))->run(
            $bookings,
            static fn (string $line) => $output->writeln($line),
            (bool) $input->getOption('dry-run'),
            $limit,
        );
        $output->writeln(\sprintf('Fertig: %d Mails geprüft, %d Belege gesendet (%d direkt verknüpft), %d verworfen.',
            $stats['candidates'], $stats['sent'], $stats['linked'], $stats['discarded']));

        return Command::SUCCESS;
    }
}
