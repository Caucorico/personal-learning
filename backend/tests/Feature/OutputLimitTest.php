<?php
declare(strict_types=1);

use Atelier\Application\{Catalog, ConsoleView, Engine, FlashcardDiscussion, Workspace};
use Atelier\Infrastructure\{ClaudeModel, ResponsesModel};

it('signale la limite de sortie à la demande concernée et enregistre la consommation du modèle', function (string $provider) {
    $catalog = new Catalog(Engine::json([
        ['provider'=>$provider, 'model'=>'modele-fixture', 'context'=>16000, 'max_output'=>2048,
            'input_usd_per_million'=>'1', 'output_usd_per_million'=>'2'],
    ]));
    $view = new ConsoleView($catalog, $this->app->tools);
    $card = $this->tool('create_flashcard', ['question'=>'Question', 'answer'=>'Réponse', 'tags'=>['test']])['id'];
    $this->app->store->change(static function (&$state) use ($provider) {
        $state['agents']['master']['model'] = $provider.'/modele-fixture';
        $state['settings']['cap'] = 1000000;
        Workspace::message($state, 'general', 'user', 'Crée des cartes.');
        Workspace::message($state, null, 'user', 'Crée des cartes par Telegram.');
    });
    $view->submitAction($this->app->store, 'comment_flashcard', ['id'=>$card, 'text'=>'Précise cette carte.']);

    $arguments = ['question'=>'Carte partielle', 'answer'=>'Réponse', 'tags'=>['test']];
    $usage = ['input_tokens'=>25, 'output_tokens'=>2048];
    if ($provider === 'openai') {
        $body = Engine::json([
            'status'=>'incomplete',
            'incomplete_details'=>['reason'=>'max_output_tokens'],
            'output'=>[
                ['type'=>'function_call', 'status'=>'completed', 'name'=>'create_flashcard',
                    'call_id'=>'complete', 'arguments'=>Engine::json($arguments)],
                ['type'=>'function_call', 'status'=>'incomplete', 'name'=>'parallel',
                    'call_id'=>'interrupted', 'arguments'=>'{"tool_uses":[{"recipient_name":"functions.create_flashcard","parameters":{"question":"Cou'],
            ],
            'usage'=>$usage,
        ]);
        $model = new ResponsesModel('https://fixture.invalid', 'test', static fn () => [200, $body]);
    } else {
        $body = Engine::json([
            'stop_reason'=>'max_tokens',
            'content'=>[['type'=>'tool_use', 'id'=>'partiel', 'name'=>'create_flashcard', 'input'=>$arguments]],
            'usage'=>$usage,
        ]);
        $model = new ClaudeModel('test', static fn () => [200, $body]);
    }

    $engine = new Engine($this->app->store, $this->app->tools, $catalog, static fn () => $model);
    $error = 'Le modèle modele-fixture a atteint sa limite de sortie (2 048 tokens). '
        .'Tu peux modifier « Limite de sortie » dans Réglages → Connexions et modèles ou envoyer une demande plus courte.';
    foreach (range(1, 3) as $turn) {
        [$id, $job] = $engine->claimNext();
        expect($engine->runClaimed($id, $job)?->getMessage())->toBe($error);
    }

    $state = $this->app->store->read();
    expect(array_column($state['jobs'], 'status'))->toBe(['failed', 'failed', 'failed']);
    expect($state['flashcards'])->toHaveCount(1)
        ->and($state['outbox'])->toBeEmpty()
        ->and(array_column($state['messages'], 'response_error'))->toBeEmpty();
    $messages = $view->snapshot($state)['messages'];
    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toMatchArray(['author'=>'user', 'text'=>'Crée des cartes.', 'response_error'=>$error]);
    expect($view->telegramMessages($state)[0]['response_error'])->toBe($error);
    expect(FlashcardDiscussion::read($state, $card)['messages'][0])->toMatchArray(['status'=>'failed', 'response_error'=>$error]);

    $events = $view->events($state, ['kind'=>'erreur'])['items'];
    expect(array_column($events, 'text'))->toBe(array_fill(0, 3, 'Limite de sortie atteinte'));
    expect($events[0]['details']['error'])->toBe($error);
    $call = $view->events($state, ['kind'=>'ia'])['items'][0];
    expect($call['details'])->toMatchArray(['outcome'=>'Échec', 'input_tokens'=>25, 'output_tokens'=>2048, 'error'=>$error]);
    expect($call['decisions'][0]['type'])->toBe('output_limit');
    expect($view->eventTrace($this->app->store, $call['id']))->toMatchArray(['response'=>$body, 'error'=>$error]);
})->with(['OpenAI'=>'openai', 'Claude'=>'anthropic']);
