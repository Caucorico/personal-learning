<?php
declare(strict_types=1);

namespace Atelier\Port;

interface StateStore
{
    public function read(): array;

    /** The callback may update its array argument by reference. Commit only on success. */
    public function change(callable $operation): mixed;

    /** Store each body separately so reading the workspace does not load past prompts. */
    public function writeModelBody(string $call, string $part, string $body): void;

    /** @return array{request: ?string, response: ?string} */
    public function modelBodies(string $call): array;
}
