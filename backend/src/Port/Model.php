<?php
declare(strict_types=1);

namespace Atelier\Port;

interface Model
{
    /** Report the request and response bodies before interpreting them.
     * An explicit output limit can be reported with output_limit_reached and the associated usage counts.
     * @param (\Closure('request'|'response', string): void)|null $trace
     */
    public function respond(array $config, string $system, array $history, array $tools, ?\Closure $trace = null): array;

    public function result(string $callId, string $output): array;
}
