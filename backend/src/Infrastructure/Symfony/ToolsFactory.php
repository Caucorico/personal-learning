<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony;

use Atelier\Application\Tools;
use Atelier\Infrastructure\Telegram;
use Atelier\Port\Program;

final class ToolsFactory
{
    public static function create(Program $program, Telegram $telegram): Tools
    {
        return new Tools($program, $telegram->hasPrivateChat());
    }
}
