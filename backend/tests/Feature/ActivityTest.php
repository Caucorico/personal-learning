<?php
declare(strict_types=1);

use Atelier\Application\{Catalog,ConsoleView,Engine,Workspace};
use Atelier\Infrastructure\ResponsesModel;

beforeEach(function () {
    $catalog = new Catalog('[{"provider":"openai","model":"fixture","context":1000,"max_output":100,"input_usd_per_million":"1","output_usd_per_million":"2"}]');
    $this->view = new ConsoleView($catalog, $this->app->tools);
    $this->jobs = $this->app->store->change(static function (&$state) {
        $state['agents']['master']['model'] = 'openai/fixture';
        $state['settings']['cap'] = 1000000;

        return [
            Workspace::queue($state, 'master', 'wake', 'Premier test de trace'),
            Workspace::queue($state, 'master', 'wake', 'Second test de trace'),
        ];
    });

    $round = 0;
    $model = new ResponsesModel('https://fixture.invalid', 'fixture-secret', function ($url, $headers, $body) use (&$round) {
        if ($round === 0) {
            $state = $this->app->store->read();
            $event = $this->view->events($state, ['kind' => 'ia'])['items'][0];
            $this->pendingTrace = $this->view->eventTrace($this->app->store, $event['id']);
            $this->pendingSnapshot = $this->view->snapshot($state);
            $this->firstRequest = $body;
        }

        return match (++$round) {
            1 => [200, Engine::json([
                'id' => 'fixture-first',
                'output' => [
                    ['type' => 'function_call', 'name' => 'get_schedule', 'arguments' => '{}', 'call_id' => 'lecture-agenda'],
                    ['type' => 'function_call', 'name' => 'get_lesson', 'arguments' => '{}', 'call_id' => 'leçon-incomplète'],
                ],
                'usage' => ['input_tokens' => 32, 'output_tokens' => 7],
            ])],
            2 => [200, '{"id":"fixture-second","output":[{"type":"message","content":[{"type":"output_text","text":"Bilan de test."}]}],"metadata":{}}'],
            3 => [0, false],
        };
    });
    $engine = new Engine($this->app->store, $this->app->tools, $catalog, fn () => $model);
    $engine->next();
    $engine->next();

    $this->state = $this->app->store->read();
    $this->events = $this->view->events($this->state, ['job' => $this->jobs[0]])['items'];
    $this->calls = array_values(array_filter($this->events, static fn ($event) => $event['kind'] === 'ia'));
    $this->tools = array_values(array_filter($this->events, static fn ($event) => isset($event['details']['tool'])));
});

it('rend le prompt consultable avant la réponse du fournisseur', function () {
    expect($this->pendingTrace['pending'])->toBeTrue();
    expect($this->pendingTrace['request'])->toBe($this->firstRequest);
    expect($this->pendingTrace['response'])->toBeNull();
});

it('réserve le budget seulement pendant l’appel et le libère même quand le coût reste inconnu', function () {
    expect($this->pendingSnapshot['budget']['held'])->toBe(1200);
    expect($this->pendingSnapshot['holds'])->toHaveCount(1);

    $snapshot = $this->view->snapshot($this->state);
    expect($snapshot['holds'])->toBeEmpty();
    expect($snapshot['budget']['held'])->toBe(0);
    expect($snapshot['budget']['available'])->toBe(999954);
});

it('rattache les deux outils d’un tour à un seul appel IA mesuré', function () {
    expect($this->calls)->toHaveCount(2);
    expect($this->tools)->toHaveCount(2);

    $measured = $this->calls[1]['details'];
    $related = $this->view->events($this->state, ['model_call' => $measured['model_call']]);

    expect($related['total'])->toBe(3);
    expect(array_column(array_column($this->tools, 'details'), 'model_call'))
        ->toBe([$measured['model_call'], $measured['model_call']]);
    expect($measured['input_tokens'])->toBe(32);
    expect($measured['output_tokens'])->toBe(7);
    expect($measured['cost'])->toBe(46);
    expect($measured['reconciled'])->toBeFalse();
});

it('conserve le prompt et la réponse de chaque tour, avec les résultats d’outils', function () {
    [$latest, $earliest] = $this->calls;
    $first = $this->view->eventTrace($this->app->store, $earliest['id']);
    $second = $this->view->eventTrace($this->app->store, $latest['id']);
    $firstInput = json_decode($first['request'], true, 512, JSON_THROW_ON_ERROR)['input'];
    $secondInput = json_decode($second['request'], true, 512, JSON_THROW_ON_ERROR)['input'];
    $toolError = $this->state['toolTraces'][$this->tools[0]['id']];

    expect($latest['has_trace'])->toBeTrue();
    expect($latest['details']['trigger'])->toBe('wake');
    expect($firstInput)->toHaveCount(1);
    expect($firstInput[0]['content'])->toContain('Premier test de trace');
    expect($secondInput)->toHaveCount(5);
    expect($secondInput[3]['call_id'])->toBe('lecture-agenda');
    expect($secondInput[4]['output'])->toBe($toolError['response']);
    expect($first['response'])->toContain('fixture-first');
    expect($second['response'])->toContain('"metadata":{}');
    expect($second['pending'])->toBeFalse();
    expect(array_column($first['decisions'], 'type'))->toBe(['get_schedule', 'get_lesson']);
    expect($first['decisions'][0]['arguments'])->toBeInstanceOf(stdClass::class);
    expect($first['decisions'][1]['error'])->toBe($this->tools[0]['details']['error']);
    expect($second['decisions'][0]['type'])->toBe('no_action');
});

it('décrit la décision de publier, expose le message à la demande et identifie la fin qui suit', function () {
    $job = $this->app->store->change(static function (&$state) {
        $state['agents']['master']['model'] = 'local';
        return Workspace::queue($state, 'master', 'wake', 'Publier un message de test');
    });
    $responses = [
        ['output' => [[
            'type' => 'function_call', 'name' => 'post_to_room', 'call_id' => 'publier',
            'arguments' => Engine::json(['room_id' => 'general', 'text' => 'Travail terminé.']),
        ]]],
        ['output' => []],
    ];
    $model = new ResponsesModel('https://fixture.invalid', 'fixture-secret', static function () use (&$responses) {
        return [200, Engine::json(array_shift($responses))];
    });
    (new Engine($this->app->store, $this->app->tools, $this->app->catalog, fn () => $model))->next();

    [$latest, $first] = $this->view->events($this->app->store->read(), ['job' => $job, 'kind' => 'ia'])['items'];
    expect($first['decisions'])->toBe([['type' => 'post_to_room', 'label' => 'Envoyer un message dans le salon Général']]);
    expect($latest['decisions'][0]['type'])->toBe('finish');
    $trace = $this->view->eventTrace($this->app->store, $first['id']);
    expect((array) $trace['decisions'][0]['arguments'])->toBe(['room_id' => 'general', 'text' => 'Travail terminé.']);
    expect($this->view->events($this->app->store->read(), ['job' => $job, 'kind' => 'ia', 'q' => 'salon Général'])['total'])->toBe(1);
    expect($this->view->decisionStatistics($this->app->store->read(), 'today')['silent_wakes']['executions'])->toBe(1);
});

it('compte chaque tour une fois et inclut les consultations dans le coût des réveils sans action', function () {
    $stats = $this->view->decisionStatistics($this->state, 'today');
    $rows = array_column($stats['decisions'], null, 'id');
    expect($rows['multiple'])->toMatchArray(['calls' => 1, 'input' => 32, 'output' => 7, 'cost' => 46]);
    expect($rows['no_action'])->toMatchArray(['calls' => 1, 'unknown_cost' => 1]);
    expect($rows['unknown'])->toMatchArray(['calls' => 1, 'unknown_cost' => 1]);
    expect($stats['silent_wakes'])->toMatchArray(['executions' => 1, 'calls' => 2, 'cost' => 46, 'unknown_cost' => 1]);

    $legacy = $this->state;
    foreach ($legacy['usage'] as &$usage) {
        unset($usage['decisions']);
    }
    unset($usage);
    expect($this->view->decisionStatistics($legacy, 'today'))->toBe($stats);
});

it('ne classe pas une réponse tronquée comme une décision de ne rien faire', function () {
    $job = $this->app->store->change(static function (&$state) {
        $state['agents']['master']['model'] = 'local';
        return Workspace::queue($state, 'master', 'wake', 'Test de réponse tronquée');
    });
    $model = new ResponsesModel('https://fixture.invalid', 'fixture-secret', static fn () => [200, '{"status":"incomplete","output":[]}']);
    (new Engine($this->app->store, $this->app->tools, $this->app->catalog, fn () => $model))->next();

    $state = $this->app->store->read();
    $event = $this->view->events($state, ['job' => $job, 'kind' => 'ia'])['items'][0];
    expect($event['decisions'][0]['type'])->toBe('unknown');
    expect($this->view->decisionStatistics($state, 'today')['silent_wakes']['executions'])->toBe(1);
});

it('ne rattache pas une publication MCP simultanée à un ancien appel utilisateur', function () {
    $job = $this->app->store->change(static function (&$state) {
        $state['agents']['master']['model'] = 'local';
        Workspace::message($state, 'general', 'user', 'Question sans réponse directe');
        return array_key_last($state['jobs']);
    });
    $model = new ResponsesModel('https://fixture.invalid', 'fixture-secret', function () {
        $this->app->tools->invoke($this->app->store, 'master', 'post_to_room', ['room_id' => 'general', 'text' => 'Publication MCP'], 'MCP');
        return [200, '{"output":[]}'];
    });
    (new Engine($this->app->store, $this->app->tools, $this->app->catalog, fn () => $model))->next();
    $call = $this->view->events($this->app->store->read(), ['job' => $job, 'kind' => 'ia'])['items'][0]['details']['model_call'];
    $this->app->store->change(static function (&$state) use ($call) {
        unset($state['usage'][$call]['decisions']);
    });

    expect($this->view->events($this->app->store->read(), ['job' => $job, 'kind' => 'ia'])['items'][0]['decisions'])->toBe([]);
});

it('conserve les arguments et le message d’erreur d’un outil', function () {
    $error = $this->tools[0];
    $trace = $this->state['toolTraces'][$error['id']];
    $response = json_decode($trace['response'], true, 512, JSON_THROW_ON_ERROR);

    expect($error['kind'])->toBe('erreur');
    expect($error['details']['call_id'])->toBe('leçon-incomplète');
    expect($trace['arguments'])->toBe('{}');
    expect($response['error'])->toBe($error['details']['error']);
});

it('totalise les tokens mesurés et les coûts connus dans l’événement de fin', function () {
    $events = $this->state['events'];
    $finished = $events[array_search('fin', array_column($events, 'kind'), true)]['details'];
    $unmeasured = $this->calls[0]['details'];

    expect($finished['model_calls'])->toBe(2);
    expect($finished['unmeasured_calls'])->toBe(1);
    expect($finished['job_input'])->toBe(32);
    expect($finished['job_output'])->toBe(7);
    expect($finished['job_cost'])->toBe(46);
    expect($finished['unpriced_calls'])->toBe(1);
    expect($unmeasured['input_tokens'])->toBeNull();
    expect($unmeasured['cost'])->toBeNull();
    expect($unmeasured['outcome'])->toBe('Terminé');
});

it('restitue le coût historiquement confirmé d’un appel sans compteurs', function () {
    $call = $this->calls[0]['details']['model_call'];
    $state = $this->state;
    $state['usage'][$call] = array_replace($state['usage'][$call], ['status' => 'recorded', 'cost' => 125, 'reconciled' => true]);

    $details = $this->view->events($state, ['job' => $this->jobs[0], 'kind' => 'ia'])['items'][0]['details'];
    $finished = $this->view->events($state, ['job' => $this->jobs[0], 'kind' => 'fin'])['items'][0]['details'];

    expect($details['cost'])->toBe(125);
    expect($details['reconciled'])->toBeTrue();
    expect($details['input_tokens'])->toBeNull();
    expect($finished['job_cost'])->toBe(171);
    expect($finished['unpriced_calls'])->toBe(0);
    expect($finished['unmeasured_calls'])->toBe(1);
});

it('distingue une panne de transport d’une réponse vide', function () {
    $event = $this->view->events($this->state, ['job' => $this->jobs[1], 'kind' => 'ia'])['items'][0];
    $failed = $this->view->events($this->state, ['job' => $this->jobs[1], 'kind' => 'erreur'])['items'][0]['details'];
    $trace = $this->view->eventTrace($this->app->store, $event['id']);

    expect($event['details']['outcome'])->toBe('Échec');
    expect($event['details']['output_tokens'])->toBeNull();
    expect($trace['error'])->toBe($event['details']['error']);
    expect($trace['request'])->not->toBeNull();
    expect($trace['response'])->toBeNull();
    expect($trace['pending'])->toBeFalse();
    expect($failed['job_cost'])->toBeNull();
    expect($failed['unpriced_calls'])->toBe(1);
});

it('reconstitue la consommation d’une ancienne exécution', function (array $recordedTokens) {
    $legacy = $this->state;
    $legacy['events'] = [[
        'at' => date(DATE_ATOM), 'kind' => 'fin', 'text' => 'Exécution terminée',
        'agent' => 'master', 'mission' => null, 'details' => ['job' => $this->jobs[0]] + $recordedTokens,
    ]];

    $details = $this->view->events($legacy, [])['items'][0]['details'];

    expect($details['job_input'])->toBe(32);
    expect($details['job_output'])->toBe(7);
    expect($details['unmeasured_calls'])->toBe(1);
    expect($details['job_cost'])->toBe(46);
    expect($details['unpriced_calls'])->toBe(1);
})->with([
    'sans compteurs' => [[]],
    'avec compteurs' => [['model_calls' => 2, 'job_input' => 32, 'job_output' => 7, 'unmeasured_calls' => 1]],
]);
