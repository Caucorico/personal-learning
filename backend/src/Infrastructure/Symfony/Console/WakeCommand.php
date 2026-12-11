<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Console;

use Atelier\Application\Workspace;
use Atelier\Port\StateStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'atelier:wake', description: 'Planifier le réveil de cette tranche de cinq minutes.')]
final class WakeCommand extends Command
{
    public function __construct(private StateStore $store)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->store->change(static function (array &$state): void {
            Workspace::wake($state, time());
        });

        return Command::SUCCESS;
    }
}
