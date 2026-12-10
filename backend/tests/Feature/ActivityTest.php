<?php
declare(strict_types=1);

use Atelier\Application\{Budget,Catalog,ConsoleView,Engine,Workspace};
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
            $event = $this->view->events($this->app->store->read(), ['kind' => 'ia'])['items'][0];
            $this->pendingTrace = $this->view->eventTrace($this->app->store, $event['id']);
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

it('restitue le coût rapproché d’un appel sans compteurs', function () {
    $call = $this->calls[0]['details']['model_call'];
    $store = $this->app->store;
    $store->change(static fn (&$state) => Budget::reconcile($state, $call, 125));

    $state = $store->read();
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
