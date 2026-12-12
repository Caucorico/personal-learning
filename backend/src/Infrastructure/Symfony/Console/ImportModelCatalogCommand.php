<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Console;

use Atelier\Application\Catalog;
use Atelier\Infrastructure\ModelRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'atelier:models:import-environment', description: 'Reprendre le catalogue et les clés de l’ancienne configuration.')]
final class ImportModelCatalogCommand extends Command
{
    public function __construct(
        private ModelRegistry $registry,
        private string $json,
        #[\SensitiveParameter] private array $keys,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->registry->importEnvironment(Catalog::environmentModels($this->json), $this->keys);
        return Command::SUCCESS;
    }
}
