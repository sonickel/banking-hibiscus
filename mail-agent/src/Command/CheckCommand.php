<?php

declare(strict_types=1);

namespace MailAgent\Command;

use MailAgent\Config;
use MailAgent\Mail\PdfText;
use MailAgent\Services;
use MailAgent\Thunderbird\FolderScanner;
use MailAgent\Thunderbird\ProfileFinder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('check', 'Prüft Thunderbird-Profil, Ordner, Server-Verbindung und Ollama')]
final class CheckCommand extends Command
{
    public function __construct(private readonly Config $config, private readonly Services $services)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ok = true;

        try {
            $profile = ProfileFinder::find($this->config->profile);
            $io->writeln("<info>✓</info> Thunderbird-Profil: $profile");
            $folders = (new FolderScanner($this->config->list('skip_folders')))->folders($profile);
            $rows = array_map(static fn (array $f) => [$f['label'], $f['type'], 'mbox' === $f['type'] ? round(filesize($f['path']) / 1048576, 1).' MB' : '–'], $folders);
            $io->table(['Ordner', 'Format', 'Größe'], $rows);
        } catch (\Throwable $e) {
            $io->writeln('<error>✗</error> '.$e->getMessage());
            $ok = false;
        }

        $io->writeln(PdfText::available() ? '<info>✓</info> pdftotext vorhanden' : '<comment>!</comment> pdftotext fehlt (sudo apt install poppler-utils): PDF-Rechnungen werden nicht gelesen');

        try {
            $ping = $this->services->server()->ping();
            $io->writeln('<info>✓</info> Banking-App erreichbar ('.$this->config->serverUrl.')'.(($ping['bank_data'] ?? false) ? '' : ', aber noch keine Bankdaten'));
        } catch (\Throwable $e) {
            $io->writeln('<error>✗</error> Banking-App: '.$e->getMessage());
            $ok = false;
        }

        if (null === $this->config->ollamaUrl) {
            $io->writeln('<comment>!</comment> Ollama abgeschaltet (OLLAMA_URL leer): nur feste Parser');
        } elseif (null !== $this->services->llm()) {
            $io->writeln('<info>✓</info> Ollama mit Modell '.$this->config->ollamaModel);
        } else {
            $io->writeln('<comment>!</comment> Ollama oder Modell '.$this->config->ollamaModel.' nicht erreichbar (ollama pull '.$this->config->ollamaModel.'): nur feste Parser');
        }

        return $ok ? Command::SUCCESS : Command::FAILURE;
    }
}
