<?php
declare(strict_types=1);

use Atelier\Application\Agenda;

it('conserve la durée écoulée pendant un changement d’heure', function () {
    $previous = date_default_timezone_get();
    date_default_timezone_set('Europe/Paris');
    try {
        $slots = Agenda::week(['spring' => [
            'title' => 'Atelier', 'start' => '2026-03-29T01:30', 'repeat' => 'once', 'duration_minutes' => 60, 'exceptions' => [],
        ]], '2026-03-23');

        expect($slots[0]['start_at'])->toBe('2026-03-29T01:30+01:00');
        expect($slots[0]['end'])->toBe('2026-03-29T03:30+02:00');
    } finally {
        date_default_timezone_set($previous);
    }
});

it('scinde une série hebdomadaire en conservant ses premières occurrences', function () {
    $monday = new DateTimeImmutable('next monday');
    $first = $monday->format('Y-m-d').'T09:00';
    $original = $monday->modify('+1 week')->format('Y-m-d').'T09:00';
    $replacement = $monday->modify('+1 week +1 day')->format('Y-m-d').'T14:30';
    $id = $this->tool('set_slot', ['title' => 'Atelier', 'start' => $first, 'repeat' => 'weekly'])['slot'];

    $new = $this->tool('edit_slot', [
        'id' => $id, 'original' => $original, 'scope' => 'following',
        'title' => 'Nouvel atelier', 'start' => $replacement, 'description' => 'Exercices', 'color' => '#426c88',
    ])['slot'];
    $agenda = $this->app->store->read()['agenda'];
    $slots = Agenda::upcoming($agenda, $monday, 21);

    expect($new)->not->toBe($id);
    expect(array_column($slots, 'title'))->toBe(['Atelier', 'Nouvel atelier', 'Nouvel atelier']);
    expect(array_column($slots, 'start'))->toBe([$first, $replacement, $monday->modify('+2 weeks +1 day')->format('Y-m-d').'T14:30']);
    expect($slots[1])->toMatchArray([
        'id' => $new, 'original' => $original, 'description' => 'Exercices', 'color' => '#426c88',
    ]);
});

it('conserve les reports historiques et les exceptions à venir lors d’une scission', function () {
    $today = new DateTimeImmutable('today');
    $start = $today->modify('-3 days')->format('Y-m-d').'T09:00';
    $pastOriginal = $today->modify('+2 days')->format('Y-m-d').'T09:00';
    $pastStart = $today->modify('-1 day')->format('Y-m-d').'T15:00';
    $futureOriginal = $today->modify('+3 days')->format('Y-m-d').'T09:00';
    $futureStart = $today->modify('+3 days')->format('Y-m-d').'T16:00';
    $this->app->store->change(static function (&$state) use ($start, $pastOriginal, $pastStart, $futureOriginal, $futureStart) {
        $state['agenda']['series'] = ['title' => 'Ancien atelier', 'start' => $start, 'repeat' => 'daily',
            'exceptions' => [$pastOriginal => $pastStart, $futureOriginal => $futureStart]];
    });
    $before = $this->app->store->read()['agenda'];
    $proposal = $this->tool('post_to_room', [
        'room_id' => 'general', 'text' => 'On se retrouve à 16 h ?', 'slot_id' => 'series', 'occurrence' => $futureStart,
    ]);

    $id = $this->tool('edit_slot', [
        'id' => 'series', 'original' => $today->modify('+1 day')->format('Y-m-d').'T09:00',
        'scope' => 'following', 'title' => 'Nouvel atelier',
    ])['slot'];
    $after = $this->app->store->read()['agenda'];
    $historical = $today->modify('-3 days');
    $future = Agenda::upcoming($after, $today);
    $reported = $this->tool('post_to_room', [
        'room_id' => 'general', 'text' => 'Nouvelle proposition', 'slot_id' => $id, 'occurrence' => $futureStart,
    ]);

    expect(Agenda::upcoming($after, $historical, 3))->toBe(Agenda::upcoming($before, $historical, 3));
    expect(array_column($future, 'original'))->not->toContain($pastOriginal);
    $moved = array_values(array_filter($future, static fn ($row) => $row['original'] === $futureOriginal));
    expect($moved)->toHaveCount(1);
    expect($moved[0])->toMatchArray(['id' => $id, 'title' => 'Nouvel atelier', 'start' => $futureStart]);
    expect($reported)->toBe($proposal);
    expect($this->app->store->read()['messages'])->toHaveCount(1);
});

it('préserve les jours écoulés quand le créneau sélectionné est un report', function () {
    $today = new DateTimeImmutable('today');
    $original = $today->modify('-3 days')->format('Y-m-d').'T09:00';
    $replacement = $today->modify('+1 day')->format('Y-m-d').'T12:00';
    $this->app->store->change(static function (&$state) use ($original, $replacement) {
        $state['agenda']['series'] = ['title' => 'Atelier', 'start' => $original, 'repeat' => 'daily',
            'exceptions' => [$original => $replacement]];
    });
    $before = $this->app->store->read()['agenda'];

    $this->tool('edit_slot', [
        'id' => 'series', 'original' => $original, 'scope' => 'following', 'title' => 'Atelier adapté',
    ]);
    $after = $this->app->store->read()['agenda'];

    $recent = $today->modify('-3 days');
    expect(Agenda::upcoming($after, $recent, 3))->toBe(Agenda::upcoming($before, $recent, 3));
    $future = Agenda::upcoming($after, $today->modify('+1 day'), 2);
    expect(array_column($future, 'title'))->toBe(['Atelier adapté', 'Atelier adapté', 'Atelier adapté']);
    expect($future[1])->toMatchArray(['id' => 'series', 'original' => $original, 'start' => $replacement]);
});

it('supprime la suite d’une récurrence même après une modification qui l’a scindée', function () {
    $day = new DateTimeImmutable('tomorrow');
    $first = $day->format('Y-m-d').'T09:00';
    $selected = $day->modify('+1 week')->format('Y-m-d').'T09:00';
    $split = $day->modify('+2 weeks')->format('Y-m-d').'T09:00';
    $moved = $day->modify('+2 weeks +2 days')->format('Y-m-d').'T14:00';
    $id = $this->tool('set_slot', ['title' => 'Atelier', 'start' => $first, 'repeat' => 'weekly'])['slot'];
    $next = $this->tool('edit_slot', [
        'id' => $id, 'original' => $split, 'scope' => 'following', 'start' => $moved,
    ])['slot'];
    $this->tool('edit_slot', [
        'id' => $next, 'original' => $split, 'scope' => 'occurrence', 'title' => 'Atelier déplacé',
    ]);

    $this->tool('delete_slot', ['id' => $id, 'original' => $selected, 'scope' => 'following']);
    $agenda = $this->app->store->read()['agenda'];

    expect(array_column(Agenda::upcoming($agenda, $day, 35), 'start'))->toBe([$first]);
    expect($agenda[$next]['exceptions'][$split])->toMatchArray(['skip' => true, 'title' => 'Atelier déplacé']);
    expect(fn () => $this->tool('edit_slot', ['id' => $next, 'original' => $split, 'scope' => 'occurrence', 'title' => 'Autre']))
        ->toThrow(DomainException::class, 'Occurrence inconnue.');
});

it('supprime la suite à partir d’une occurrence reportée en conservant les créneaux écoulés', function () {
    $today = new DateTimeImmutable('today');
    $first = $today->modify('-5 days')->format('Y-m-d').'T09:00';
    $original = $today->modify('-3 days')->format('Y-m-d').'T09:00';
    $later = $today->modify('+2 days')->format('Y-m-d').'T09:00';
    $this->app->store->change(static function (&$state) use ($today, $first, $original, $later) {
        $state['agenda']['series'] = ['title' => 'Atelier', 'start' => $first, 'repeat' => 'daily', 'exceptions' => [
            $original => $today->modify('+1 day')->format('Y-m-d').'T14:00',
            $later => $today->modify('-1 day')->format('Y-m-d').'T17:00',
        ]];
    });
    $before = $this->app->store->read()['agenda'];

    $this->tool('delete_slot', ['id' => 'series', 'original' => $original, 'scope' => 'following']);
    $after = $this->app->store->read()['agenda'];

    expect(Agenda::upcoming($after, $today->modify('-5 days'), 5))->toBe(Agenda::upcoming($before, $today->modify('-5 days'), 5));
    expect(Agenda::upcoming($after, $today->modify('+1 day')))->toBeEmpty();
});
