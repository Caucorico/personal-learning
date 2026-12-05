<?php
declare(strict_types=1);

namespace Atelier\Port;

interface StateStore
{
    public function read(): array;

    /** The callback may update its array argument by reference. Commit only on success. */
    public function change(callable $operation): mixed;
}
