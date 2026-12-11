<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'atelier:verify', description: 'Tester le parcours local et les invariants dans des données temporaires.')]
final class VerifyCommand extends Command
{
    public function __construct(private string $projectDir)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pest = $this->projectDir.'/vendor/bin/pest';
        if (!is_file($pest)) {
            $output->writeln('<error>Installe les dépendances Composer de développement pour exécuter Pest.</error>');
            return Command::FAILURE;
        }

        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($pest).' --ci --configuration '
            .escapeshellarg($this->projectDir.'/phpunit.xml'), $status);

        return $status;
    }
}
