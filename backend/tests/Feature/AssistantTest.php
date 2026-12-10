<?php
declare(strict_types=1);

use Atelier\Application\{Engine,Workspace};
use Atelier\Port\Model;

it('délègue une mission et publie le bilan après le retour de l’assistant', function () {
    $project = $this->tool('save_project', ['title' => 'Biologie', 'goal' => 'Choisir un parcours'])['project'];
    $model = new class($project) implements Model {
        public array $contexts = [];

        public function __construct(private string $project) {}

        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            $context = json_decode($history[0]['content'], true, 512, JSON_THROW_ON_ERROR);
            $this->contexts[] = $context;
            $round = count($history);
            $call = match ([$context['trigger'], $round]) {
                ['wake', 1] => ['create_agent', ['name' => 'Iris', 'role' => 'Préparer la biologie']],
                ['wake', 2] => ['delegate_task', [
                    'agent_id' => json_decode($history[1]['output'], true, 512, JSON_THROW_ON_ERROR)['agent_id'],
                    'project' => $this->project,
                    'prompt' => 'Prépare une première activité.',
                ]],
                ['mission', 1] => ['save_work', [
                    'mission_id' => $context['mission_id'],
                    'title' => 'Observer une feuille',
                    'content' => 'Document détaillé réservé au fil de travail.',
                ]],
                ['mission', 2] => ['submit_result', [
                    'mission_id' => $context['mission_id'],
                    'summary' => 'Activité prête.',
                    'references' => json_decode($history[1]['output'], true, 512, JSON_THROW_ON_ERROR)['reference'],
                ]],
                ['submit_result', 1] => ['post_to_room', [
                    'room_id' => 'general', 'text' => 'Iris a préparé ton activité de biologie.',
                ]],
                default => null,
            };

            return [
                'text' => '', 'counts' => ['input' => 0, 'output' => 0], 'items' => [],
                'calls' => $call ? [['name' => $call[0], 'args' => $call[1], 'id' => 'call-'.$round]] : [],
            ];
        }

        public function result(string $callId, string $output): array
        {
            return ['id' => $callId, 'output' => $output];
        }
    };
    $this->app->store->change(static fn (&$state) => Workspace::queue($state, 'master', 'wake', 'Réveil de test'));
    $engine = new Engine($this->app->store, $this->app->tools, $this->app->catalog, fn () => $model);

    expect($engine->next())->toBeTrue();
    expect($engine->next())->toBeTrue();
    expect($engine->next())->toBeTrue();

    $state = $this->app->store->read();
    $context = end($model->contexts);
    $reference = array_key_last($state['works']);
    $document = $this->tool('read_work', ['reference' => $reference]);

    expect(array_column($state['messages'], 'text'))->toBe(['Iris a préparé ton activité de biologie.']);
    expect($context['agent_id'])->toBe('master');
    expect(json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->not->toContain('Document détaillé');
    expect($document['project'])->toBe($project);
    expect($document['title'])->toBe('Observer une feuille');
});

it('comptabilise un appel en cours sans exécuter ses outils après la suppression du salon', function () {
    $room = $this->app->store->change(fn (&$state) => $this->view->act($state, 'room', ['agent' => 'master', 'name' => 'Discussion']));
    $this->app->store->change(static fn (&$state) => Workspace::message($state, $room, 'user', 'Agenda ?'));
    $delete = fn () => $this->tool('delete_room', ['id' => $room]);
    $model = new class($delete) implements Model {
        public function __construct(private Closure $delete) {}

        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            ($this->delete)();

            return ['text' => '', 'counts' => ['input' => 10, 'output' => 5], 'items' => [], 'calls' => [
                ['name' => 'post_to_room', 'args' => ['room_id' => 'general', 'text' => 'Réponse tardive'], 'id' => 'publish'],
            ]];
        }

        public function result(string $callId, string $output): array
        {
            return ['id' => $callId, 'output' => $output];
        }
    };
    $engine = new Engine($this->app->store, $this->app->tools, $this->app->catalog, fn () => $model);

    expect($engine->next())->toBeTrue();

    $state = $this->app->store->read();
    expect(array_column($state['jobs'], 'status'))->toBe(['cancelled']);
    expect(array_column($state['messages'], 'text'))->toBe(['Agenda ?']);
    expect(array_values($state['usage'])[0])->toMatchArray(['status' => 'recorded', 'input' => 10, 'output' => 5]);
});
