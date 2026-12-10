<?php
declare(strict_types=1);

use Atelier\Application\{DecisionTimeline,Workspace};
use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('compare la consommation par assistant et déclencheur sur la période choisie', function () {
    $this->app->store->change(static function (&$state) {
        $state['settings']['period'] = 'day';
        $assistant = Workspace::agent($state, 'Ada', 'Suivre une mission de test.');
        $wake = Workspace::queue($state, 'master', 'wake', 'Réveil de test');
        $web = Workspace::queue($state, 'master', 'user', 'Message web', 'general');
        $state['jobs'][$web]['origin'] = 'web';
        $telegram = Workspace::queue($state, 'master', 'user', 'Message Telegram');
        $state['jobs'][$telegram]['origin'] = 'telegram';
        $mission = Workspace::queue($state, $assistant, 'mission', 'Mission de test');
        $internal = Workspace::queue($state, $assistant, 'message_agent', 'Échange interne');
        $assistantMessage = Workspace::queue($state, $assistant, 'user', 'Message à Ada');
        $today = new DateTimeImmutable('today');
        $current = ['at' => $today->format(DATE_ATOM), 'model' => 'openai/fixture'];
        $state['usage'] = [
            'wake' => $current + ['agent' => 'master', 'job' => $wake, 'status' => 'recorded', 'input' => 80, 'output' => 20, 'cost' => 90],
            'wake-held' => $current + ['agent' => 'master', 'job' => $wake, 'status' => 'held', 'reserved' => 500],
            'web' => $current + ['agent' => 'master', 'job' => $web, 'status' => 'recorded', 'input' => 10, 'output' => 5, 'cost' => 12],
            'telegram' => $current + ['agent' => 'master', 'job' => $telegram, 'status' => 'recorded', 'input' => 7, 'output' => 3, 'cost' => 6],
            'mission' => $current + ['agent' => $assistant, 'job' => $mission, 'status' => 'recorded', 'input' => 30, 'output' => 15, 'cost' => 35],
            'internal' => $current + ['agent' => $assistant, 'job' => $internal, 'status' => 'recorded', 'cost' => 65, 'reconciled' => true],
            'assistant-message' => $current + ['agent' => $assistant, 'job' => $assistantMessage, 'status' => 'recorded', 'input' => 8, 'output' => 2, 'cost' => 9],
            'legacy' => $current + ['agent' => 'master', 'job' => 'ancien', 'status' => 'recorded', 'input' => 0, 'output' => 0, 'cost' => 0],
            'previous' => ['at' => $today->modify('first day of previous month')->format(DATE_ATOM)]
                + $current + ['agent' => 'master', 'job' => $wake, 'status' => 'recorded', 'input' => 40, 'output' => 10, 'cost' => 60],
        ];
    });

    $today = $this->http->json('/api/statistics?period=today');
    expect($this->http->json('/api/statistics?period=budget'))->toBe($today);
    expect($today)->toHaveCount(5);
    $master = array_column(array_filter($today, static fn ($row) => $row['agent'] === 'master'), null, 'trigger');
    $assistant = array_column(array_filter($today, static fn ($row) => $row['agent'] !== 'master'), null, 'trigger');

    expect($master['wake'])->toMatchArray([
        'calls' => 2, 'input' => 80, 'output' => 20,
        'cost' => 90, 'unknown_tokens' => 1, 'unknown_cost' => 1,
    ]);
    expect($master['user'])->toMatchArray(['calls' => 2, 'input' => 17, 'output' => 8, 'cost' => 18]);
    expect($assistant['user'])->toMatchArray(['calls' => 1, 'input' => 8, 'output' => 2, 'cost' => 9]);
    expect($assistant['mission'])->toMatchArray(['calls' => 2, 'input' => 30, 'output' => 15, 'cost' => 100, 'unknown_tokens' => 1, 'unknown_cost' => 0]);
    expect($master['unknown'])->toMatchArray(['calls' => 1, 'cost' => 0, 'unknown_cost' => 0]);

    $previous = $this->http->json('/api/statistics?period=previous');
    expect($previous)->toHaveCount(1);
    expect($previous[0])->toMatchArray(['trigger' => 'wake', 'agent' => 'master', 'calls' => 1, 'cost' => 60]);
    expect($this->http->request('/api/statistics?period=inconnue')['status'])->toBe(400);
});

it('retourne les courbes de décisions et les minutes à zéro entre deux dates', function () {
    $this->app->store->change(static function (&$state) {
        $entries = [
            ['12:29:59', [['type' => 'reply_room']]],
            ['12:30:00', [['type' => 'reply_room']]],
            ['12:30:45', [['type' => 'reply_room']]],
            ['12:32:10', [['type' => 'get_schedule'], ['type' => 'get_usage']]],
            ['12:33:10', []],
            ['12:34:00', [['type' => 'reply_room']]],
        ];
        foreach ($entries as [$time, $decisions]) {
            $state['usage'][] = ['job' => 'test', 'at' => (new DateTimeImmutable('2026-12-10T'.$time))->format(DATE_ATOM),
                'status' => 'held', 'reserved' => 100, 'decisions' => $decisions];
        }
    });

    $query = http_build_query(['from' => '2026-12-10T12:30', 'until' => '2026-12-10T12:34', 'unit' => 'minute']);
    $timeline = $this->http->json('/api/statistics/decisions/timeline?'.$query);
    expect($timeline['unit'])->toBe('minute');
    expect(array_map(static fn ($date) => substr($date, 11, 5), $timeline['buckets']))->toBe(['12:30', '12:31', '12:32', '12:33']);
    $series = array_column($timeline['series'], null, 'id');
    expect($series['reply_room'])->toMatchArray(['total' => 2, 'counts' => [2, 0, 0, 0]]);
    expect($series['multiple']['counts'])->toBe([0, 0, 1, 0]);
    expect($series['unknown']['counts'])->toBe([0, 0, 0, 1]);
});

it('adapte la granularité automatique et valide les périodes', function () {
    $url = '/api/statistics/decisions/timeline?';
    $dates = ['from' => '2026-11-15T10:00', 'until' => '2027-01-01T00:00'];
    $automatic = $this->http->json($url.http_build_query($dates + ['unit' => 'auto']));
    $months = $this->http->json($url.http_build_query($dates + ['unit' => 'month']));
    expect($automatic['unit'])->toBe('day');
    expect(array_map(static fn ($date) => substr($date, 0, 10), $months['buckets']))->toBe(['2026-11-01', '2026-12-01']);
    expect($months['series'])->toBeEmpty();
    expect($this->http->request($url.http_build_query($dates + ['unit' => 'minute']))['status'])->toBe(400);
    expect($this->http->request($url.http_build_query(['from' => $dates['until'], 'until' => $dates['from']]))['status'])->toBe(400);
    expect($this->http->request($url.http_build_query($dates + ['unit' => 'quarter']))['status'])->toBe(400);
});

it('compte séparément les deux heures de même nom au changement d’heure', function () {
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Paris');
    try {
        $state = Workspace::initial();
        foreach (['2026-10-25T02:15:00+02:00', '2026-10-25T02:15:00+01:00'] as $date) {
            $state['usage'][] = ['job' => 'test', 'at' => $date, 'decisions' => [['type' => 'no_action']]];
        }
        $timeline = DecisionTimeline::forRange($state, ['from' => '2026-10-25T01:30', 'until' => '2026-10-25T04:30', 'unit' => 'hour']);
    } finally {
        date_default_timezone_set($timezone);
    }
    expect(array_slice($timeline['buckets'], 1, 2))->toBe(['2026-10-25T02:00:00+02:00', '2026-10-25T02:00:00+01:00']);
    expect($timeline['series'][0]['counts'])->toBe([0, 1, 1, 0, 0]);
});
