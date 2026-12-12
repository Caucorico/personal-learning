<?php
declare(strict_types=1);

use Atelier\Application\{Agenda,Workspace};
use Atelier\Infrastructure\JsonStore;

it('donne accès aux 365 leçons et à leurs consignes d’origine', function () {
    $modules = $this->app->program->modules();
    $lesson = $this->tool('get_lesson', ['project' => 'electronique', 'lesson' => 'L365']);

    expect($modules)->toHaveCount(53);
    expect(array_sum(array_map(static fn ($module) => count($module['lessons']), $modules)))->toBe(365);
    expect($lesson['source']['jour'])->toBe(365);
});

it('garde les échanges de mission privés et remet le bilan au Master', function () {
    $project = $this->tool('save_project', ['title' => 'Moteur', 'goal' => 'Déplacer un personnage'])['project'];
    $assistant = $this->tool('create_agent', ['name' => 'Ada', 'role' => 'Assister sur le moteur'])['agent_id'];
    $mission = $this->tool('delegate_task', ['agent_id' => $assistant, 'prompt' => 'Tester un vecteur', 'project' => $project]);
    expect(fn () => $this->tool('message_agent', ['mission_id' => $mission['mission_id'], 'text' => 'Message refusé'], $assistant))
        ->toThrow(DomainException::class, 'Outil indisponible.');
    $this->tool('message_agent', ['mission_id' => $mission['mission_id'], 'text' => 'question-privee-unique']);
    $this->tool('post_to_room', ['room_id' => $mission['room_id'], 'text' => 'Question visible'], $assistant);
    $this->tool('submit_result', ['mission_id' => $mission['mission_id'], 'summary' => 'Résultat interne'], $assistant);

    $state = $this->app->store->read();
    $snapshot = $this->view->snapshot($state);

    expect(array_column($state['messages'], 'text'))->toBe(['Question visible']);
    expect(json_encode($snapshot, JSON_THROW_ON_ERROR))->not->toContain('question-privee-unique');
    expect($state['missions'][$mission['mission_id']]['status'])->toBe('done');
    expect(fn () => $this->tool('post_to_room', ['room_id' => 'general', 'text' => 'x'], $assistant))
        ->toThrow(DomainException::class);
});

it('programme un seul réveil silencieux par tranche de cinq minutes', function () {
    $this->app->store->change(static function (&$state) {
        Workspace::wake($state, 1800);
        Workspace::wake($state, 1801);
    });

    expect($this->app->store->read()['jobs'])->toHaveCount(1);

    $this->app->engine->next();
    $state = $this->app->store->read();

    expect($state['usage'])->toHaveCount(1);
    expect($state['messages'])->toBeEmpty();
});

it('répond après un appel d’outil et conserve la conversation après réouverture', function () {
    $this->app->store->change(static fn (&$state) => Workspace::message($state, 'general', 'user', 'Agenda ?'));

    $this->app->engine->next();

    $state = $this->app->store->read();
    $reopened = new JsonStore($this->app->dir, Workspace::initial());

    expect($state['usage'])->toHaveCount(2);
    expect(array_column($state['messages'], 'author'))->toBe(['user', 'master']);
    expect($reopened->read()['messages'])->toBe($state['messages']);
});

it('reporte une occurrence sans modifier la récurrence', function () {
    $day = new DateTimeImmutable('tomorrow');
    $original = $day->format('Y-m-d').'T17:15';
    $replacement = $day->format('Y-m-d').'T18:00';
    $slot = $this->tool('set_slot', ['title' => 'Atelier', 'start' => $original, 'repeat' => 'daily'])['slot'];
    $this->tool('postpone_slot', ['id' => $slot, 'original' => $original, 'start' => $replacement]);

    $upcoming = Agenda::upcoming($this->app->store->read()['agenda'], $day);

    expect(array_slice(array_column($upcoming, 'start'), 0, 2))->toBe([$replacement, $day->modify('+1 day')->format('Y-m-d').'T17:15']);
});

it('calcule la progression à partir des tentatives conservées', function () {
    $lesson = ['project' => 'electronique', 'lesson' => 'L001'];
    $this->tool('record_session', $lesson + ['summary' => 'Confusion sur les unités', 'status' => 'a_revoir']);
    $this->tool('record_session', $lesson + ['summary' => 'Exercice réussi', 'status' => 'acquis']);

    $progress = $this->tool('get_progress', ['project' => 'electronique']);

    expect($progress['sessions'])->toBe(2);
    expect($progress['lessons']['L001'])->toBe('acquis');
});

it('publie une seule proposition pour une occurrence donnée', function () {
    $day = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
    $slot = $this->tool('set_slot', ['title' => 'Atelier', 'start' => $day.'T17:15', 'repeat' => 'daily'])['slot'];
    $this->tool('postpone_slot', ['id' => $slot, 'original' => $day.'T17:15', 'start' => $day.'T18:00']);
    $proposal = [
        'room_id' => 'general', 'text' => 'Prêt pour la séance ?',
        'slot_id' => $slot, 'occurrence' => $day.'T18:00',
    ];

    $first = $this->tool('post_to_room', $proposal);
    $retry = $this->tool('post_to_room', $proposal);

    expect($retry['message'])->toBe($first['message']);
    expect($this->app->store->read()['messages'])->toHaveCount(1);
});
