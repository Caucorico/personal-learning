<?php
declare(strict_types=1);

use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('charge une semaine complète avec ses récurrences et les occurrences reportées', function () {
    $this->app->store->change(static function (&$state) {
        $state['agenda'] = [
            'daily' => ['title' => 'Atelier quotidien', 'start' => '2026-03-22T09:00', 'repeat' => 'daily',
                'exceptions' => ['2026-03-23T09:00' => '2026-03-30T10:30']],
            'weekly' => ['title' => 'Atelier du mardi', 'start' => '2026-03-17T17:30', 'repeat' => 'weekly', 'exceptions' => []],
            'once' => ['title' => 'Rendez-vous unique', 'start' => '2026-03-30T12:00', 'repeat' => 'once', 'exceptions' => []],
        ];
    });

    $first = $this->http->json('/api/agenda?start=2026-03-23');
    $second = $this->http->json('/api/agenda?start=2026-03-30');

    expect(array_column($first, 'start'))->toBe([
        '2026-03-24T09:00', '2026-03-24T17:30', '2026-03-25T09:00', '2026-03-26T09:00',
        '2026-03-27T09:00', '2026-03-28T09:00', '2026-03-29T09:00',
    ]);
    expect(array_column($first, 'id'))->toContain('weekly')->not->toContain('once');
    expect(array_slice(array_column($second, 'start'), 0, 3))->toBe([
        '2026-03-30T09:00', '2026-03-30T10:30', '2026-03-30T12:00',
    ]);
    expect($second[1]['id'])->toBe('daily');
    expect($second[1]['original'])->toBe('2026-03-23T09:00');
    expect($second[2]['id'])->toBe('once');
    expect($second[2]['duration_minutes'])->toBeNull();
    expect($second[2]['end'])->toBeNull();
});

it('modifie les détails et l’heure d’une seule occurrence, avec une description effaçable', function () {
    $tomorrow = new DateTimeImmutable('tomorrow');
    $first = $tomorrow->format('Y-m-d').'T09:00';
    $next = $tomorrow->modify('+1 day')->format('Y-m-d').'T09:00';
    $id = $this->http->action('slot', [
        'title' => 'Atelier', 'start' => $first, 'repeat' => 'daily',
        'description' => 'Préparer un exercice', 'color' => '#1357aa', 'duration_minutes' => 45,
    ])['result']['slot'];

    $result = $this->http->action('edit_slot', [
        'id' => $id, 'original' => $first, 'scope' => 'occurrence',
        'title' => 'Révision', 'description' => '', 'color' => '#d88b33', 'start' => $tomorrow->format('Y-m-d').'T11:30',
        'duration_minutes' => 75,
    ]);
    [$edited, $unchanged] = $this->http->json('/api/agenda?start='.$tomorrow->format('Y-m-d'));

    expect($result['result']['slot'])->toBe($id);
    expect($edited)->toMatchArray([
        'original' => $first, 'title' => 'Révision', 'description' => '', 'color' => '#d88b33',
        'start' => $tomorrow->format('Y-m-d').'T11:30', 'duration_minutes' => 75,
    ]);
    expect($unchanged)->toMatchArray([
        'original' => $next, 'start' => $next, 'title' => 'Atelier', 'description' => 'Préparer un exercice', 'color' => '#1357aa',
        'duration_minutes' => 45,
    ]);
});

it('supprime un créneau ponctuel de l’agenda en conservant ses données', function () {
    $day = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
    $original = $day.'T09:00';
    $id = $this->http->action('slot', ['title' => 'Atelier', 'start' => $original])['result']['slot'];
    $target = ['id' => $id, 'original' => $original, 'scope' => 'occurrence'];

    expect($this->http->action('delete_slot', $target)['result']['slot'])->toBe($id);
    expect($this->http->json('/api/agenda?start='.$day))->toBeEmpty();
    expect($this->http->json('/api/state')['agenda'])->toBeEmpty();
    expect($this->http->action('edit_slot', $target + ['title' => 'Autre']))->toHaveKey('error');
    expect($this->app->store->read()['agenda'][$id])->toMatchArray(['title' => 'Atelier', 'start' => $original])
        ->toHaveKey('deleted_at');
});

it('supprime une seule occurrence reportée par MCP et conserve ses voisines', function () {
    $tomorrow = new DateTimeImmutable('tomorrow');
    $first = $tomorrow->format('Y-m-d').'T09:00';
    $original = $tomorrow->modify('+1 day')->format('Y-m-d').'T09:00';
    $moved = $tomorrow->modify('+1 day')->format('Y-m-d').'T11:00';
    $third = $tomorrow->modify('+2 days')->format('Y-m-d').'T09:00';
    $id = $this->http->action('slot', ['title' => 'Atelier', 'start' => $first, 'repeat' => 'daily'])['result']['slot'];
    $this->http->action('postpone', ['id' => $id, 'original' => $original, 'start' => $moved]);
    $proposal = ['room_id' => 'general', 'text' => 'Atelier à 11 h ?', 'slot_id' => $id, 'occurrence' => $moved];
    $this->http->rpc('post_to_room', $proposal);

    $result = $this->http->rpc('delete_slot', ['id' => $id, 'original' => $original, 'scope' => 'occurrence']);
    $slots = $this->http->json('/api/agenda?start='.$tomorrow->format('Y-m-d'));
    $schedule = $this->http->rpc('get_schedule');
    $mcpSlots = json_decode($schedule['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

    expect($result['result'])->not->toHaveKey('isError');
    expect(array_slice(array_column($slots, 'start'), 0, 2))->toBe([$first, $third]);
    expect(array_column($slots, 'original'))->not->toContain($original);
    expect(array_column($mcpSlots, 'start'))->not->toContain($original, $moved);
    expect($this->http->rpc('post_to_room', $proposal)['result']['isError'])->toBeTrue();
    expect($this->app->store->read()['messages'])->toHaveCount(1);
});

it('inclut les créneaux qui se poursuivent au-delà du début de la semaine', function () {
    $this->app->store->change(static function (&$state) {
        $state['agenda'] = [
            'overnight' => ['title' => 'Atelier de nuit', 'start' => '2026-03-29T22:30', 'repeat' => 'once',
                'duration_minutes' => 120, 'exceptions' => []],
            'on-boundary' => ['title' => 'Fin à minuit', 'start' => '2026-03-29T23:30', 'repeat' => 'once',
                'duration_minutes' => 30, 'exceptions' => []],
            'exception' => ['title' => 'Atelier hebdomadaire', 'start' => '2026-03-22T21:00', 'repeat' => 'weekly',
                'duration_minutes' => 30, 'exceptions' => ['2026-03-29T21:00' => ['start' => '2026-03-29T23:45', 'duration_minutes' => 60]]],
        ];
    });

    $slots = $this->http->json('/api/agenda?start=2026-03-30');

    expect(array_column($slots, 'id'))->toBe(['overnight', 'exception', 'exception']);
    expect(array_map(static fn ($slot) => substr($slot['end'], 0, 16), $slots))
        ->toBe(['2026-03-30T00:30', '2026-03-30T00:45', '2026-04-05T21:30']);
});

it('permet au Master de choisir et de modifier la durée par MCP', function () {
    $list = $this->http->json('/mcp', 'POST', ['Authorization: Bearer http-test-only'], [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
    ]);
    $tools = array_column($list['result']['tools'], null, 'name');
    foreach (['set_slot', 'edit_slot'] as $name) {
        expect($tools[$name]['inputSchema']['properties']['duration_minutes'])
            ->toMatchArray(['type' => 'integer', 'minimum' => 1]);
    }

    $day = new DateTimeImmutable('tomorrow');
    $first = $day->format('Y-m-d').'T09:00';
    $third = $day->modify('+2 days')->format('Y-m-d').'T09:00';
    $created = $this->http->rpc('set_slot', [
        'title' => 'Exercices', 'start' => $first, 'repeat' => 'daily', 'duration_minutes' => 45,
    ]);
    $id = json_decode($created['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['slot'];

    $this->http->rpc('edit_slot', ['id' => $id, 'original' => $first, 'scope' => 'occurrence', 'duration_minutes' => 75]);
    $this->http->rpc('edit_slot', ['id' => $id, 'original' => $third, 'scope' => 'occurrence', 'duration_minutes' => 90]);
    $this->http->rpc('edit_slot', ['id' => $id, 'original' => $third, 'scope' => 'following', 'duration_minutes' => 90]);
    $schedule = $this->http->rpc('get_schedule');
    $slots = json_decode($schedule['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

    expect(array_slice(array_column($slots, 'duration_minutes'), 0, 4))->toBe([75, 45, 90, 90]);
    expect(substr($slots[0]['end'], 0, 16))->toBe($day->format('Y-m-d').'T10:15');
    expect((new DateTimeImmutable($slots[2]['end']))->getTimestamp() - (new DateTimeImmutable($slots[2]['start_at']))->getTimestamp())
        ->toBe(90 * 60);
});

it('transmet le projet associé aux créneaux par MCP et dans le contexte du Master', function () {
    $day = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
    $this->http->action('slot', ['title' => 'Atelier lié', 'start' => $day.'T09:00', 'project' => 'electronique']);
    $this->http->action('slot', ['title' => 'Créneau libre', 'start' => $day.'T11:00']);
    $expected = ['Atelier lié' => 'electronique', 'Créneau libre' => null];

    $schedule = $this->http->rpc('get_schedule');
    $slots = json_decode($schedule['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

    expect(array_column($slots, 'project', 'title'))->toBe($expected);

    $this->http->action('message', ['room' => 'general', 'text' => 'Consulter mon agenda']);
    expect($this->http->console('atelier:work', '--once'))->toBe(0);
    $events = $this->http->json('/api/events?kind=ia')['items'];
    $first = end($events);
    $trace = $this->http->json('/api/events/'.$first['id'].'/trace');
    $prompt = json_decode($trace['request'], true, 512, JSON_THROW_ON_ERROR);
    $context = json_decode($prompt['messages'][0]['content'], true, 512, JSON_THROW_ON_ERROR);

    expect(array_column($context['agenda'], 'project', 'title'))->toBe($expected);
});

it('refuse une durée invalide et utilise trente minutes par défaut à la création', function () {
    $start = (new DateTimeImmutable('tomorrow'))->format('Y-m-d').'T09:00';
    $arguments = ['title' => 'Exercices', 'start' => $start];
    foreach ([0, -5, 1.5, '30', null, PHP_INT_MAX] as $duration) {
        expect($this->http->rpc('set_slot', $arguments + ['duration_minutes' => $duration])['result']['isError'])->toBeTrue();
    }
    $this->http->action('slot', $arguments);
    $slots = $this->http->json('/api/agenda?start='.substr($start, 0, 10));

    expect($slots)->toHaveCount(1);
    expect($slots[0]['duration_minutes'])->toBe(30);
});

it('refuse de supprimer, de modifier ou de créer un créneau passé', function () {
    $yesterday = (new DateTimeImmutable('yesterday'))->format('Y-m-d').'T09:00';
    $tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d').'T09:00';
    $this->app->store->change(static function (&$state) use ($yesterday) {
        $state['agenda']['series'] = ['title' => 'Atelier', 'start' => $yesterday, 'repeat' => 'daily', 'exceptions' => []];
    });
    $original = $this->app->store->read()['agenda'];

    $error = 'Les créneaux passés sont en lecture seule.';
    foreach (['occurrence', 'following'] as $scope) {
        expect($this->http->action('delete_slot', [
            'id' => 'series', 'original' => $yesterday, 'scope' => $scope,
        ])['error'])->toBe($error);
        expect($this->http->action('edit_slot', [
            'id' => 'series', 'original' => $yesterday, 'scope' => $scope, 'title' => 'Nouveau titre',
        ])['error'])->toBe($error);
    }
    expect($this->http->action('postpone', ['id' => 'series', 'original' => $yesterday, 'start' => $tomorrow])['error'])->toBe($error);
    expect($this->http->action('slot', ['id' => 'series', 'title' => 'Renommer', 'start' => $tomorrow])['error'])->toBe($error);
    expect($this->http->action('slot', ['title' => 'Ajouter au passé', 'start' => $yesterday])['error'])->toBe($error);
    expect($this->http->action('edit_slot', [
        'id' => 'series', 'original' => $tomorrow, 'scope' => 'following', 'start' => $yesterday,
    ])['error'])->toBe($error);
    expect($this->app->store->read()['agenda'])->toBe($original);
});

it('refuse une date de début invalide pour la grille', function (string $query) {
    $response = $this->http->request('/api/agenda'.$query);

    expect($response['status'])->toBe(400);
})->with([
    'date manquante' => [''],
    'date impossible' => ['?start=2026-02-30'],
    'paramètre tableau' => ['?start[]=2026-03-23'],
]);
