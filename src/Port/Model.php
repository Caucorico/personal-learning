<?php
declare(strict_types=1);

namespace Atelier\Port;

interface Model
{
    /** Return text, structured tool calls, provider history items and reported token counts. */
    public function respond(array $config, string $system, array $history, array $tools): array;

    public function result(string $callId, string $output): array;
}
