<?php

declare(strict_types=1);

namespace MailAgent\Command;

use MailAgent\Config;
use MailAgent\Services;
use MailAgent\Thunderbird\ProfileFinder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('index', 'Liest neue Mails aus Thunderbird in den lokalen Index (ohne KI)')]
final class IndexCommand extends Command
{
    public function __construct(private readonly Config $config, private readonly Services $services)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $profile = ProfileFinder::find($this->config->profile);
        $t = microtime(true);
        $r = $this->services->indexer()->run($profile, static fn (string $f) => $output->isVerbose() && $output->writeln('  '.$f));
        $s = $this->services->store()->stats();
        $output->writeln(\sprintf('Index: %d Ordner, %d Mails gelesen, %d aufgenommen, %d entfernt (%.0f s). Insgesamt %d Mails, davon %d mit Beträgen.',
            $r['folders'], $r['read'], $r['added'], $r['removed'], microtime(true) - $t, $s['unique'], $s['with_amounts']));

        return Command::SUCCESS;
    }
}
