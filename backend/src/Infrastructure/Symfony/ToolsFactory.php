<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony;

use Atelier\Application\{Catalog, Tools};
use Atelier\Infrastructure\Telegram;
use Atelier\Port\Program;

final class ToolsFactory
{
    public static function create(Program $program, Telegram $telegram, Catalog $catalog): Tools
    {
        return new Tools($program, $telegram->hasPrivateChat(), $catalog);
    }
}
