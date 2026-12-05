<?php
declare(strict_types=1);

namespace Atelier\Port;

interface Program
{
    public function modules(): array;
    public function lesson(string $id): array;
}
