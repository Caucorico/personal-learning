<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony;

use Atelier\Application\{Catalog, Tools};
use Atelier\Infrastructure\{Searxng, Telegram};
use Atelier\Port\Program;

final class ToolsFactory
{
    public static function create(Program $program, Telegram $telegram, Catalog $catalog, Searxng $searxng): Tools
    {
        return new Tools($program, $telegram->hasPrivateChat(), $catalog, $searxng->isConfigured() ? $searxng : null);
    }
}
