<?php
declare(strict_types=1);

use Atelier\Application\{Budget,Catalog,ConsoleView,Engine,Workspace};
use Atelier\Port\Model;

beforeEach(function () {
    $this->catalog = new Catalog('[{"provider":"openai","model":"test","context":1000,"max_output":100,"input_usd_per_million":"10","output_usd_per_million":"20"}]');
    $this->modelConfig = $this->catalog->models()['openai/test'];
    $view = new ConsoleView($this->catalog, $this->app->tools);

    $this->existingAgent = $this->tool('create_agent', ['name' => 'Ada', 'role' => 'Tester le modèle local'])['agent_id'];
    $this->app->store->change(fn (&$state) => $view->act($state, 'settings', ['cap' => '0.02', 'period' => 'day', 'default' => 'openai/test']));
    $this->newAgent = $this->tool('create_agent', ['name' => 'Noé', 'role' => 'Tester le budget'])['agent_id'];
});

it('copie le modèle par défaut à la création d’un assistant', function () {
    $agents = $this->app->store->read()['agents'];

    expect($agents[$this->newAgent]['model'])->toBe('openai/test');
    expect($agents[$this->existingAgent]['model'])->toBe('local');
});

it('partage le plafond entre assistants et comptabilise les dépenses en microdollars', function () {
    $store = $this->app->store;
    $reservation = $store->change(function (&$state) {
        $job = Workspace::queue($state, $this->newAgent, 'wake', 'Appel en cours');
        $state['jobs'][$job]['status'] = 'running';
        return Budget::reserve($state, $this->newAgent, 'openai/test', $this->modelConfig, $job);
    });

    expect(Budget::summary($store->read(), $this->newAgent)['held'])->toBe(12000);

    expect(fn () => $store->change(fn (&$state) => Budget::reserve($state, 'master', 'openai/test', $this->modelConfig, 't2')))
        ->toThrow(DomainException::class);

    $store->change(fn (&$state) => Budget::settle($state, $reservation, $this->modelConfig, ['input' => 10, 'output' => 5]));
    $balance = Budget::summary($store->read(), $this->newAgent);

    expect($balance['personal'])->toBe(200);
    expect($balance['available'])->toBe(19800);
});

it('applique un plafond nul avant d’appeler le fournisseur et trace le refus', function () {
    $this->app->store->change(function (&$state) {
        $state['settings']['cap'] = 0;
        Workspace::queue($state, $this->newAgent, 'wake', 'Test du plafond nul');
    });
    $model = new class implements Model {
        public int $calls = 0;

        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            ++$this->calls;
            throw new RuntimeException('Aucun appel attendu.');
        }

        public function result(string $callId, string $output): array
        {
            return [];
        }
    };

    (new Engine($this->app->store, $this->app->tools, $this->catalog, fn () => $model))->next();
    $events = $this->app->store->read()['events'];
    $last = end($events);

    expect($model->calls)->toBe(0);
    expect($last['kind'])->toBe('erreur');
    expect($last['details'])->toHaveKey('job');
    expect($last['details']['error'])->toBe('Budget insuffisant pour couvrir cet appel.');
});

it('libère les réservations des exécutions interrompues avant de reprendre la file', function () {
    $store = $this->app->store;
    [$next, $interrupted, $reservation] = $store->change(function (&$state) {
        $next = Workspace::queue($state, 'master', 'user', 'Message prioritaire', 'general');
        $interrupted = Workspace::queue($state, $this->newAgent, 'wake', 'Appel interrompu');
        $state['jobs'][$interrupted]['status'] = 'running';
        $reservation = Budget::reserve($state, $this->newAgent, 'openai/test', $this->modelConfig, $interrupted);
        $state['usage']['legacy'] = ['uncertain' => true] + $state['usage'][$reservation];
        return [$next, $interrupted, $reservation];
    });
    $view = new ConsoleView($this->catalog, $this->app->tools);
    $before = $view->snapshot($store->read());
    expect($before['budget']['held'])->toBe(12000);
    expect(array_column($before['holds'], 'id'))->toBe([$reservation]);

    $engine = new Engine($store, $this->app->tools, $this->catalog, fn () => throw new LogicException('Aucun appel attendu.'));
    expect($engine->claimNext()[0])->toBe($next);

    $state = $store->read();
    $after = $view->snapshot($state);
    expect($state['jobs'][$interrupted]['status'])->toBe('interrupted');
    expect($after['budget']['available'])->toBe(20000);
    expect($after['holds'])->toBeEmpty();
    expect(Budget::executionTotals($state, $interrupted)['unpriced_calls'])->toBe(2);
});
