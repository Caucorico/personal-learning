<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Messenger;

final readonly class RunWorkspaceJob
{
    public function __construct(public string $id, public array $job) {}
}
