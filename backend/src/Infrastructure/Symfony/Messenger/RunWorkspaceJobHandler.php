<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Messenger;

use Atelier\Application\Engine;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(fromTransport: 'atelier')]
final class RunWorkspaceJobHandler
{
    public function __construct(private Engine $engine) {}

    public function __invoke(RunWorkspaceJob $message): void
    {
        $failure = $this->engine->runClaimed($message->id,$message->job);
        if ($failure !== null) {
            throw $failure;
        }
    }
}
