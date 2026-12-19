<?php
declare(strict_types=1);

namespace Atelier\Port;

interface WebSearch
{
    public function search(string $query, ?string $language): array;
}
