<?php
declare(strict_types=1);

it('partage le plafond entre deux processus concurrents', function () {
    $this->app->store->change(static function (&$state) {
        $state['settings']['cap'] = 1500;
    });
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Paris');
        $store = new Atelier\Infrastructure\JsonStore($argv[1], Atelier\Application\Workspace::initial());
        try {
            $store->change(static function (&$state) {
                $job = Atelier\Application\Workspace::queue($state, 'master', 'wake', 'Appel concurrent');
                $state['jobs'][$job]['status'] = 'running';
                Atelier\Application\Budget::reserve($state, 'master', 'test', [
                    'context' => 1000, 'output' => 100, 'input_rate' => 1000000, 'output_rate' => 1000000,
                ], $job);
                usleep(30000);
            });
        } catch (DomainException) {
            exit(3);
        }
        PHP;
    $streams = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ];
    $processes = [];

    try {
        for ($i = 0; $i < 2; ++$i) {
            $process = proc_open([PHP_BINARY, '-r', $script, $this->app->dir], $streams, $pipes, dirname(__DIR__, 2));
            if ($process === false) {
                throw new RuntimeException('Impossible de lancer le processus de réservation.');
            }
            $processes[] = $process;
        }
    } finally {
        $codes = array_map('proc_close', $processes);
    }

    sort($codes);
    expect($codes)->toBe([0, 3]);
    expect($this->app->store->read()['usage'])->toHaveCount(1);
});
