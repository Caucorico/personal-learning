<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{ArrayInput, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'atelier:work', description: 'Traiter les messages et missions.')]
final class WorkCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Traiter au plus une exécution.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $options = ['receivers' => ['atelier'], '--sleep' => '0.65'];
        if ($input->getOption('once')) {
            $options += ['--limit' => 1, '--stop-when-empty' => true];
        }
        return $this->getApplication()->find('messenger:consume')->run(new ArrayInput($options), $output);
    }
}
