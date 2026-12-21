<?php
declare(strict_types=1);

use Atelier\Application\{Budget, Prompts, Workspace};
use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('sert la page française, la session et le bundle React', function () {
    $page = $this->http->request('/');
    $script = $this->http->request('/app.js');
    $stylesheet = $this->http->request('/app.css');

    expect($page['status'])->toBe(200);
    expect($page['body'])->toContain('Atelier personnel', 'id="atelier-root"', 'src="/app.js"');
    expect($page['body'])->toMatch('/name="csrf" content="[^"]+"/');
    $headers = strtolower(implode("\n", $page['headers']));
    expect($headers)->toContain('set-cookie:', 'httponly', 'samesite=strict', 'content-security-policy:', 'x-content-type-options: nosniff')
        ->toMatch('/^cache-control: [^\n]*\bno-store\b/m');
    expect($script['status'])->toBe(200);
    expect($script['body'])->toContain('atelier-root', 'react-dom');
    expect(implode("\n", $script['headers']))->toContain('application/javascript');
    expect($stylesheet['status'])->toBe(200);
    expect(implode("\n", $stylesheet['headers']))->toContain('text/css');
});

it('sert le moteur et l’affichage Mermaid dans des documents isolés', function () {
    $page = $this->http->request('/');
    expect(implode("\n", $page['headers']))->toContain("style-src 'self'", "frame-ancestors 'none'");

    foreach (['/mermaid-renderer', '/mermaid-viewer'] as $path) {
        $document = $this->http->request($path);
        $asset = $path.'.js';
        $script = $this->http->request($asset, headers: ['Origin: null']);

        expect($document['status'])->toBe(200);
        expect($document['body'])->toContain('src="'.$asset.'"', 'crossorigin="anonymous"');
        expect(implode("\n", $document['headers']))->toContain("frame-ancestors 'self'", 'sandbox allow-scripts');
        expect($script['status'])->toBe(200);
        expect(strtolower(implode("\n", $script['headers'])))->toContain(
            'application/javascript', 'access-control-allow-origin: *', 'x-content-type-options: nosniff',
        );
        expect($this->http->request($asset, 'POST', ['Origin: null'])['status'])->toBe(403);
        expect($this->http->request($asset, headers: ['Origin: null', 'Host: example.invalid'])['status'])->toBe(403);
    }

    expect($this->http->request('/app.js', headers: ['Origin: null'])['status'])->toBe(403);
});

it('refuse une action sans jeton CSRF et une origine étrangère', function () {
    $missingCsrf = $this->http->request('/api/action', 'POST', [], ['action' => 'wake']);
    $foreignOrigin = $this->http->request('/api/state', 'GET', ['Origin: https://example.invalid']);
    $foreignHost = $this->http->request('/app.js', 'GET', ['Host: example.invalid']);

    expect($missingCsrf['status'])->toBe(403);
    expect($foreignOrigin['status'])->toBe(403);
    expect($foreignHost['status'])->toBe(403);
});

it('déduplique le renvoi d’un message et exécute la conversation avec le worker local', function () {
    $message = ['room' => 'general', 'text' => 'Consulter mon agenda', 'request_id' => 'test-retry'];
    $contextPath = '/api/rooms/general/context';
    expect($this->http->json($contextPath)['context'])->toMatchArray(['model'=>'local','preview'=>true]);
    $first = $this->http->action('message', $message);
    $retry = $this->http->action('message', $message);

    expect($first)->toHaveKey('result');
    expect($retry)->toBe($first);
    expect($this->http->console('atelier:work', '--once'))->toBe(0);

    $state = $this->http->json('/api/state');
    expect(array_column($state['messages'], 'author'))->toBe(['user', 'master']);
    expect($state['budget']['cost'])->toBe(0);
    $context = $this->http->json($contextPath)['context'];
    expect($context['remaining_estimate'])->toBe($context['window']-$context['input_estimate']-$context['output_reserved'])
        ->and($context)->not->toHaveKey('preview');
});

it('restitue le prompt et la réponse de chaque tour du simulateur', function () {
    $this->http->action('message', ['room' => 'general', 'text' => 'Consulter mon agenda']);
    expect($this->http->console('atelier:work', '--once'))->toBe(0);

    $state = $this->http->json('/api/state');
    $journal = $this->http->request('/api/events?kind=ia');
    $calls = json_decode($journal['body'], true, 512, JSON_THROW_ON_ERROR)['items'];
    expect($calls)->toHaveCount(2);
    [$latest, $earliest] = $calls;
    $trace = $this->http->json('/api/events/'.$latest['id'].'/trace');
    $prompt = json_decode($trace['request'], true, 512, JSON_THROW_ON_ERROR);
    $reply = json_decode($trace['response'], true, 512, JSON_THROW_ON_ERROR);

    expect($latest['has_trace'])->toBeTrue();
    expect($latest['details']['job'])->toBe($earliest['details']['job']);
    expect($latest['details']['model_call'])->not->toBe($earliest['details']['model_call']);
    expect($latest['details']['cost'])->toBe(0);
    expect($latest['decisions'][0])->toBe(['type' => 'reply_room', 'label' => 'Répondre dans le salon Général']);
    expect($earliest['decisions'][0]['type'])->toBe('get_schedule');
    expect($trace['decisions'][0]['arguments'])->toBe(['channel' => 'web', 'room_id' => 'general', 'text' => $reply['text']]);
    $finished = $this->http->json('/api/events?kind=fin&job='.$latest['details']['job'])['items'][0]['details'];
    expect($finished['job_cost'])->toBe(0);
    expect($finished['unpriced_calls'])->toBe(0);
    expect($journal['body'])->not->toContain('Consulter mon agenda');
    expect($prompt['messages'])->toHaveCount(2);
    expect($prompt['messages'][1]['id'])->toBe('agenda');
    expect($reply['text'])->toBe($state['messages'][1]['text']);
});

it('sépare les prompts en texte intégral et leurs historiques par assistant et par situation', function () {
    $path = '/api/prompts';
    $assistant = $this->http->action('agent', ['name'=>'Hébreu','role'=>'Enseigner l’hébreu'])['result'];
    $room = $this->http->action('room', ['agent'=>$assistant,'name'=>'Hébreu'])['result'];
    $this->app->store->change(static function (&$state) {
        for ($i=0; $i<7; ++$i) {
            Workspace::agent($state,'Assistant '.$i,'Aider');
        }
    });
    expect($this->http->request($path, authenticate: false)['status'])->toBe(401)
        ->and($this->http->json($path))->toMatchArray(['page'=>1,'pages'=>2,'total'=>9])
        ->and(array_column($this->http->json($path)['items'], 'id'))->toContain('master', $assistant)
        ->and($this->http->json($path.'?page=2')['items'])->toHaveCount(1);

    $chat = $path.'/master/chat';
    $wake = $path.'/master/wake';
    $tutor = $path.'/'.$assistant.'/chat';
    $initial = $this->http->json($chat.'/1');
    $assistantIndex = $this->http->json($path.'/'.$assistant);
    expect($assistantIndex['situations'])->toHaveKey('chat')->not->toHaveKey('wake')
        ->and($this->http->json($path.'/master')['situations'])->toHaveKeys(['chat','wake','telegram','flashcard','private_thread','mission_message','mission_result'])
        ->and($initial['text'])->toContain('Tu accompagnes l’utilisateur', 'get_room_history', 'Dans tool_cache');

    $run = function (string $agent, string $situation, int $version) {
        expect($this->http->console('atelier:work', '--once'))->toBe(0);
        $call = $this->http->json('/api/events?kind=ia')['items'][0];
        expect($call['agent'])->toBe($agent)
            ->and($call['details'])->toMatchArray(['prompt_situation'=>$situation,'prompt_version'=>$version]);
        $trace = $this->http->json('/api/events/'.$call['id'].'/trace');
        return json_decode($trace['request'], true, 512, JSON_THROW_ON_ERROR)['system'];
    };
    $send = fn(string $id) => $this->http->action('message', ['room'=>$id,'text'=>'Consulter mon agenda']);
    $save = fn(string $agent, string $situation, string $text) =>
        $this->http->action('save_prompt', compact('agent','situation','text'));

    $send('general');
    expect($run('master','chat',1))->toBe($initial['text']);
    $text = "Mon chat.\nLes caractères {{#master}} sont du texte.";
    expect($save('master','chat',$text)['result'])->toBe(2)
        ->and($save('master','chat',$text)['result'])->toBe(2)
        ->and($save('master','wake','Réveil personnalisé')['result'])->toBe(2)
        ->and($save($assistant,'chat','Chat Hébreu')['result'])->toBe(2)
        ->and($this->http->json($chat.'/2')['text'])->toBe($text)
        ->and($this->http->json($wake.'/2')['text'])->toBe('Réveil personnalisé')
        ->and($this->http->json($tutor.'/2')['text'])->toBe('Chat Hébreu')
        ->and($this->http->json('/api/rooms/general/context')['context'])->toMatchArray(['preview'=>true,'prompt_version'=>2])
        ->and($save($assistant,'wake','Situation invalide'))->toHaveKey('error');

    $send('general');
    expect($run('master','chat',2))->toBe($text);
    $this->http->console('atelier:wake');
    expect($run('master','wake',2))->toBe('Réveil personnalisé');
    $send($room);
    expect($run($assistant,'chat',2))->toBe('Chat Hébreu');

    $this->app->store->change(static function (&$state) {
        for ($i=3; $i<=10; ++$i) {
            Prompts::save($state, 'master', 'chat', 'Exemple '.$i);
        }
    });
    $scope = ['agent'=>'master','situation'=>'chat'];
    $index = $path.'/master?situation=chat';
    expect($this->http->json($index))->toMatchArray(['active_id'=>10,'page'=>1,'pages'=>2,'total'=>10])
        ->and(array_column($this->http->json($index.'&page=2')['items'], 'id'))->toBe([2,1])
        ->and($this->http->action('activate_prompt', $scope + ['id'=>1])['result'])->toBe(1)
        ->and($this->http->json($path.'/master?situation=wake'))->toMatchArray(['active_id'=>2,'total'=>2])
        ->and($this->http->json($path.'/'.$assistant.'?situation=chat'))->toMatchArray(['active_id'=>2,'total'=>2]);
    $send('general');
    expect($run('master','chat',1))->toBe($initial['text']);
});

it('exécute le réveil silencieux du cron et expose son appel dans la consommation', function () {
    $this->http->action('message', ['room' => 'general', 'text' => 'Consulter mon agenda']);
    expect($this->http->console('atelier:work', '--once'))->toBe(0);
    $messages = $this->http->json('/api/state')['messages'];

    expect($this->http->console('atelier:wake'))->toBe(0);
    expect($this->http->console('atelier:work', '--once'))->toBe(0);

    $state = $this->http->json('/api/state');
    expect($state['messages'])->toBe($messages);
    expect(array_column($state['events'], 'kind'))->toContain('réveil');
    expect($this->http->json('/api/usage?period=all')[0]['calls'])->toBe(3);
    $stats = $this->http->json('/api/statistics/decisions?period=all');
    expect(array_column($stats['decisions'], 'calls', 'id'))->toBe(['get_schedule' => 1, 'reply_room' => 1, 'no_action' => 1]);
    expect($stats['silent_wakes'])->toMatchArray(['executions' => 1, 'calls' => 1, 'cost' => 0]);
});

it('poursuit avec Messenger après une erreur et récupère les anciennes clés numériques', function () {
    $interrupted = '1234567890123456';
    $failed = '1234567890123457';
    $finalizationFailed = '1234567890123458';
    $successful = '1234567890123459';
    $local = $this->app->catalog->available('local');
    $this->app->store->change(static function (&$state) use ($interrupted, $failed, $finalizationFailed, $successful, $local): void {
        $broken = Workspace::missionAgent($state, 'modèle-indisponible', 'Assistant sans modèle');
        $template = Workspace::queue($state, 'master', 'wake', 'Réveil de test');
        $job = $state['jobs'][$template];
        unset($state['jobs'][$template]);
        $state['jobs'][$interrupted] = array_replace($job, ['status'=>'running']);
        $state['jobs'][$failed] = array_replace($job, ['agent'=>$broken]);
        $state['jobs'][$finalizationFailed] = $job;
        $state['jobs'][$successful] = $job;
        $call = Budget::reserve($state, 'master', 'local', $local, $finalizationFailed);
        $state['usage'][$call]['cost'] = []; // Force a TypeError when finalization totals this job.
        Workspace::event($state, 'réveil', 'Ancien événement', details: ['job'=>(int) $interrupted]);
    });

    expect($this->http->console('messenger:consume', 'atelier', '--stop-when-empty'))->toBe(0);

    $jobs = $this->app->store->read()['jobs'];
    expect($jobs[$interrupted]['status'])->toBe('interrupted')
        ->and($jobs[$failed]['status'])->toBe('failed')
        ->and($jobs[$finalizationFailed]['status'])->toBe('interrupted')
        ->and($jobs[$successful]['status'])->toBe('done');
    $history = $this->http->json('/api/events?job='.$interrupted);
    expect($history['total'])->toBe(2)
        ->and($history['items'][0]['details']['job'])->toBe($interrupted);
    $finished = $this->http->json('/api/events?kind=fin&job='.$successful)['items'][0]['details'];
    expect($finished['job'])->toBe($successful)->and($finished['model_calls'])->toBe(1);
});

it('reclasse une réponse directe enregistrée sous un ancien libellé ou sans décision', function (?string $room, string $type, string $oldType) {
    $this->app->store->change(static fn (&$state) => Workspace::message($state, $room, 'user', 'Question historique'));
    expect($this->http->console('atelier:work', '--once'))->toBe(0);
    $event = $this->http->json('/api/events?kind=ia')['items'][0];
    $call = $event['details']['model_call'];
    $this->app->store->change(static function (&$state) use ($call, $oldType) {
        $decision = &$state['usage'][$call]['decisions'][0];
        $decision['type'] = $oldType;
        $publication = array_reverse($state['events'])[1];
        $state['messages'][$decision['message_id']]['at'] = (new DateTimeImmutable($publication['at']))->modify('-1 second')->format(DATE_ATOM);
    });
    expect($this->http->json('/api/events?kind=ia')['items'][0]['decisions'][0]['type'])->toBe($type);

    $this->app->store->change(static function (&$state) use ($call) {
        unset($state['usage'][$call]['decisions']);
    });
    $recovered = $this->http->json('/api/events?kind=ia')['items'][0];
    $trace = $this->http->json('/api/events/'.$event['id'].'/trace');
    $stats = $this->http->json('/api/statistics/decisions?period=all');
    expect($recovered['decisions'][0]['type'])->toBe($type);
    expect($trace['decisions'][0]['arguments']['text'])->toStartWith('Mode local');
    expect(array_column($stats['decisions'], 'calls', 'id'))->toBe(['get_schedule' => 1, $type => 1]);
})->with([
    'salon web' => ['general', 'reply_room', 'post_to_room'],
    'Telegram' => [null, 'reply_telegram', 'send_message'],
]);

it('expose une leçon par HTTP et le budget par MCP', function () {
    $lesson = $this->http->json('/api/program?lesson=L001');
    $response = $this->http->rpc('get_usage', id: 2);

    expect($lesson['source']['titre'])->toBe('Sécurité 5 V');
    expect($response['result']['content'][0])->toHaveKey('text');
});

it('masque un projet supprimé et ses données liées dans les lectures ordinaires', function () {
    $assistant = $this->tool('create_agent', ['name' => 'Ada', 'role' => 'Aider'])['agent_id'];
    $mission = $this->tool('delegate_task', ['agent_id' => $assistant, 'project' => 'electronique', 'prompt' => 'Préparer un montage']);
    $work = $this->tool('save_work', ['mission_id' => $mission['mission_id'], 'title' => 'Montage', 'content' => 'Contenu'], $assistant);
    $this->tool('record_session', ['project' => 'electronique', 'summary' => 'Montage testé']);
    $start = (new DateTimeImmutable('tomorrow'))->format('Y-m-d').'T12:00';
    $slot = $this->tool('set_slot', ['project' => 'electronique', 'title' => 'Atelier', 'start' => $start])['slot'];
    $this->tool('post_to_room', ['room_id' => $mission['room_id'], 'text' => 'Montage prêt', 'slot_id' => $slot, 'occurrence' => $start]);
    $rpc = fn (string $tool, ?array $arguments = null) => $this->http->rpc($tool, $arguments)['result'];
    $content = fn (array $rpcResult) => json_decode($rpcResult['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

    $deleted = $this->http->action('delete_project', ['id' => 'electronique'])['result'];
    $snapshot = $this->http->json('/api/state');
    $stored = $this->app->store->read();

    expect($deleted['deleted_at'])->toBe((new DateTimeImmutable($deleted['deleted_at']))->format(DATE_ATOM));
    expect($content($rpc('delete_project', ['id' => 'electronique'])))->toBe($deleted);
    expect($content($rpc('list_deleted_projects')))->toBe([
        ['id' => 'electronique', 'title' => $stored['projects']['electronique']['title'], 'deleted_at' => $deleted['deleted_at']],
    ]);
    expect($content($rpc('list_deleted_rooms'))[0]['id'])->toBe($mission['room_id']);
    expect(array_keys($snapshot['rooms']))->toBe(['general']);
    expect(array_keys($snapshot['agents']))->toContain($assistant);
    foreach (['projects', 'sessions', 'progress', 'messages', 'documents', 'missions'] as $key) {
        expect($snapshot[$key])->toBeEmpty();
    }
    expect($this->http->request('/api/program?lesson=L001')['status'])->toBe(400);
    expect($this->http->request('/api/work?id='.$work['reference'])['status'])->toBe(400);
    expect($rpc('get_project', ['project' => 'electronique'])['isError'])->toBeTrue();
    expect($rpc('save_project', ['id' => 'electronique', 'title' => 'Montage', 'goal' => 'Tester'])['isError'])->toBeTrue();
    expect($rpc('read_work', ['reference' => $work['reference']])['isError'])->toBeTrue();
    expect($content($rpc('search_memory', ['query' => 'Montage'])))->toBeEmpty();
    expect($content($rpc('get_schedule'))[0])->toMatchArray(['id' => $slot, 'project' => null, 'proposal' => null]);
    expect($this->app->engine->next())->toBeFalse();
    expect($stored['messages'])->toHaveCount(1);
    expect($stored['sessions'])->toHaveCount(1);
    expect($stored['works'])->toHaveKey($work['reference']);
    expect(array_column($stored['jobs'], 'status'))->toBe(['cancelled']);
});

it('supprime indépendamment un salon et un assistant, et protège le Master et Général', function () {
    $assistant = $this->http->action('agent', ['name' => 'Ada', 'role' => 'Aider'])['result'];
    $room = $this->http->action('room', ['agent' => $assistant, 'name' => 'Questions'])['result'];
    $otherRoom = $this->http->action('room', ['agent' => $assistant, 'name' => 'Révisions'])['result'];
    $message = ['room' => $room, 'text' => 'Une question', 'request_id' => 'question'];
    $this->http->action('message', $message);

    expect($this->http->rpc('delete_room', ['id' => $room])['result'])->not->toHaveKey('isError');
    expect($this->http->action('message', $message))->toHaveKey('error');
    expect($this->http->json('/api/state')['rooms'])->toHaveKey($otherRoom);
    expect($this->http->action('delete_agent', ['id' => $assistant]))->toHaveKey('result');
    expect($this->http->action('room', ['agent' => $assistant, 'name' => 'Autre']))->toHaveKey('error');
    expect($this->http->action('token', ['agent' => $assistant]))->toHaveKey('error');
    expect($this->http->action('delete_room', ['id' => 'general']))->toHaveKey('error');
    expect($this->http->rpc('delete_agent', ['id' => 'master'])['result']['isError'])->toBeTrue();

    $snapshot = $this->http->json('/api/state');
    $deleted = json_decode($this->http->rpc('list_deleted_agents')['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    expect(array_keys($snapshot['agents']))->toBe(['master']);
    expect(array_keys($snapshot['rooms']))->toBe(['general']);
    expect($snapshot['messages'])->toBeEmpty();
    expect($deleted[0])->toMatchArray(['id' => $assistant, 'name' => 'Ada']);
    expect($deleted[0])->toHaveKey('deleted_at');
});

it('expose les messages Telegram sur leur point d’entrée en lecture seule', function () {
    $this->app->store->change(static function (&$state) {
        Workspace::message($state, null, 'user', 'Question privée Telegram');
        Workspace::message($state, null, 'master', 'Réponse privée Telegram');
    });

    $messages = $this->http->json('/api/telegram');
    $dashboard = $this->http->request('/api/state');
    $write = $this->http->request('/api/telegram', 'POST', [], ['text' => 'exemple']);

    expect(array_column($messages, 'text'))->toBe(['Question privée Telegram', 'Réponse privée Telegram']);
    expect($messages[1]['delivery'])->toBe(['queued']);
    expect($dashboard['body'])->not->toContain('privée Telegram');
    expect($write['status'])->toBe(404);
});
