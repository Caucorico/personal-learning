<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Console;

use Atelier\Application\{Engine, Workspace};
use Atelier\Infrastructure\Telegram;
use Atelier\Port\StateStore;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'atelier:work', description: 'Traiter les messages et missions.')]
final class WorkCommand extends Command
{
    public function __construct(
        private string $dataDir,
        private StateStore $store,
        private Engine $engine,
        private Telegram $telegram,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Traiter au plus une exécution.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lock = fopen($this->dataDir.'/worker.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Verrou du worker indisponible.');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Un worker traite déjà cet atelier.');
            }

            $once = $input->getOption('once');
            $lastPoll = 0;
            $lastTelegramError = null;
            do {
                if ($this->telegram->isConfigured() && time() - $lastPoll >= 5) {
                    $lastPoll = time();
                    try {
                        $this->telegram->tick();
                        $lastTelegramError = null;
                    } catch (Throwable $e) {
                        $details = array_filter(['source' => 'Telegram', 'error' => $e->getMessage(), 'code' => $e->getCode()]);
                        if ($lastTelegramError !== $details) {
                            error_log($e->getMessage());
                            $this->store->change(static function (array &$state) use ($details): void {
                                Workspace::event($state, 'erreur', 'Échec de la communication avec Telegram', details: $details);
                            });
                            $lastTelegramError = $details;
                        }
                    }
                }

                $worked = $this->engine->next();
                if (!$once && !$worked) {
                    usleep(650000);
                }
            } while (!$once);
        } finally {
            fclose($lock);
        }

        return Command::SUCCESS;
    }
}
