<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Messenger;

use Atelier\Application\{Engine, Workspace};
use Atelier\Infrastructure\Telegram;
use Atelier\Port\StateStore;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Throwable;

final class WorkspaceReceiver implements ReceiverInterface, CloseableTransportInterface
{
    /** @var resource|null */
    private $lock = null;
    private int $lastPoll = 0;
    private ?array $lastTelegramError = null;

    public function __construct(
        private string $dataDir,
        private StateStore $store,
        private Engine $engine,
        private Telegram $telegram,
    ) {}

    public function get(): iterable
    {
        $this->lockWorker();
        $this->pollTelegram();
        $picked = $this->engine->claimNext();
        if ($picked === null) {
            return [];
        }
        [$id,$job] = $picked;
        return [new Envelope(new RunWorkspaceJob($id,$job), [new TransportMessageIdStamp($id)])];
    }

    public function ack(Envelope $envelope): void
    {
        // The handler commits the terminal status together with the journal event.
    }

    public function reject(Envelope $envelope): void
    {
        // A failure before the terminal commit leaves the job running. Preserve it for review.
        $this->engine->interrupt($envelope->getMessage()->id);
    }

    public function close(): void
    {
        if ($this->lock !== null) {
            fclose($this->lock);
            $this->lock = null;
        }
    }

    private function lockWorker(): void
    {
        if ($this->lock !== null) {
            return;
        }
        $lock = fopen($this->dataDir.'/worker.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Verrou du worker indisponible.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Un worker traite déjà cet atelier.');
        }
        $this->lock = $lock;
    }

    private function pollTelegram(): void
    {
        if (!$this->telegram->isConfigured() || time() - $this->lastPoll < 5) {
            return;
        }
        $this->lastPoll = time();
        try {
            $this->telegram->tick();
            $this->lastTelegramError = null;
        } catch (Throwable $e) {
            $details = array_filter(['source'=>'Telegram','error'=>$e->getMessage(),'code'=>$e->getCode()]);
            if ($this->lastTelegramError !== $details) {
                error_log($e->getMessage());
                $this->store->change(static function (array &$state) use ($details): void {
                    Workspace::event($state, 'erreur', 'Échec de la communication avec Telegram', details: $details);
                });
                $this->lastTelegramError = $details;
            }
        }
    }
}
