<?php
declare(strict_types=1);

use Atelier\Application\{Engine, Workspace};
use Atelier\Port\Model;
use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

it('sépare le fil privé des tuteurs du fil de mission et permet un aller-retour via MCP', function () {
    [$tutor,$room,$otherRoom,$worker,$mission] = $this->app->store->change(static function (&$state) {
        $tutor = Workspace::agent($state,'Ada','Aider sur les révisions');
        $other = Workspace::agent($state,'Léa','Suivre un autre projet');
        $room = Workspace::id();
        $otherRoom = Workspace::id();
        $state['rooms'][$room] = ['name'=>'Révisions','agent'=>$tutor,'project'=>'electronique'];
        $state['rooms'][$otherRoom] = ['name'=>'Autre sujet','agent'=>$other,'project'=>null];
        $worker = Workspace::missionAgent($state,'local','Agent de mission');
        $mission = Workspace::id();
        $state['missions'][$mission] = ['agent'=>$worker,'model'=>'local','status'=>'open','room'=>null,'project'=>null,'thread'=>[]];
        $state['agent_tokens'][$tutor] = hash('sha256','test-tutor');
        $state['agent_tokens'][$worker] = hash('sha256','test-worker');
        return [$tutor,$room,$otherRoom,$worker,$mission];
    });

    $rpc = fn (string $token, string $method, array $params = []): array =>
        $this->http->json('/mcp','POST',['Authorization: Bearer '.$token],[
            'jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params,
        ]);
    $call = static fn (string $token, string $name, array $arguments): array =>
        $rpc($token,'tools/call',compact('name','arguments'));
    $names = static fn (string $token): array => array_column($rpc($token,'tools/list')['result']['tools'],'name');
    $content = static fn (array $response): array =>
        json_decode($response['result']['content'][0]['text'],true,512,JSON_THROW_ON_ERROR);

    expect($names('test-tutor'))->toContain('message_master','get_tutor_thread')->not->toContain('message_agent','message_tutor');
    expect($names('test-worker'))->toContain('message_agent')->not->toContain('message_master','message_tutor','get_tutor_thread');
    expect($names('http-test-only'))->toContain('message_agent','message_tutor','get_tutor_thread')->not->toContain('message_master');
    expect($call('test-tutor','message_agent',['mission_id'=>$mission,'text'=>'Appel interdit']))->toHaveKey('error');
    expect($call('test-worker','message_master',['room_id'=>$room,'text'=>'Appel interdit']))->toHaveKey('error');
    expect($call('test-tutor','message_master',['room_id'=>$otherRoom,'text'=>'Autre salon'])['result']['isError'])->toBeTrue();
    expect($call('test-tutor','get_tutor_thread',['room_id'=>$otherRoom])['result']['isError'])->toBeTrue();

    $question = 'Peux-tu préciser la priorité des révisions ?';
    $reply = 'Commence par le montage.';
    $sent = $content($call('test-tutor','message_master',['room_id'=>$room,'text'=>$question]));
    expect($sent)->toHaveKeys(['room_id','message_id']);

    $model = new class($reply) implements Model {
        public array $requests = [];

        public function __construct(private string $reply) {}

        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            $context = json_decode($history[0]['content'],true,512,JSON_THROW_ON_ERROR);
            $this->requests[] = [$context,array_column($tools,'name')];
            $calls = $context['trigger'] === 'message_master' && count($history) === 1
                ? [['id'=>'reply','name'=>'message_tutor','args'=>['room_id'=>$context['tutor_thread']['room_id'],'text'=>$this->reply]]]
                : [];
            return ['text'=>'','calls'=>$calls,'items'=>[],'counts'=>['input'=>50,'output'=>12]];
        }

        public function result(string $callId, string $output): array
        {
            return ['role'=>'tool','content'=>$output];
        }
    };
    $engine = new Engine($this->app->store,$this->app->tools,$this->app->catalog,static fn() => $model);
    expect($engine->next())->toBeTrue()->and($engine->next())->toBeTrue();
    [$masterRequest,$masterTools] = $model->requests[0];
    [$tutorRequest,$tutorTools] = $model->requests[2];
    expect($masterRequest)->toMatchArray(['agent_id'=>'master','mission_id'=>null,'message'=>$question]);
    expect($masterRequest['tutor_thread'])->toMatchArray(['room_id'=>$room,'tutor_id'=>$tutor,'tutor_name'=>'Ada','project'=>'electronique']);
    expect($masterTools)->toContain('message_tutor')->not->toContain('post_to_room','message_master');
    expect($tutorRequest)->toMatchArray(['agent_id'=>$tutor,'mission_id'=>null,'message'=>$reply]);
    expect($tutorTools)->toContain('message_master')->not->toContain('post_to_room','message_agent');
    $thread = $content($call('test-tutor','get_tutor_thread',['room_id'=>$room]));
    expect(array_column($thread['messages'],'text'))->toBe([$question,$reply]);
    expect($this->http->json('/api/state')['messages'])->toBe([]);

    $job = $this->app->store->change(static fn(&$state) => Workspace::queue($state,$worker,'mission','Travail',null,$mission));
    $this->app->tools->invoke($this->app->store,$worker,'message_agent',['mission_id'=>$mission,'text'=>'Question de mission'],
        'IA',['job'=>$job],$mission);
    $state = $this->app->store->read();
    expect(array_column($state['missions'][$mission]['thread'],'text'))->toBe(['Question de mission']);
    expect(array_column($state['tutor_threads'][$room],'text'))->toBe([$question,$reply]);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('rejette un appel MCP sans authentification', function () {
    $response = $this->http->request('/mcp', 'POST');

    expect($response['status'])->toBe(401);
    expect(implode("\n", $response['headers']))->toContain('WWW-Authenticate: Bearer')->not->toContain('Set-Cookie:');
});

it('authentifie MCP avant de vérifier la méthode HTTP et applique la restriction d’origine', function () {
    $authorization = ['Authorization: Bearer http-test-only'];
    $unauthenticated = $this->http->request('/mcp');
    $authenticated = $this->http->request('/mcp', 'GET', $authorization);
    $foreignOrigin = $this->http->request('/mcp', 'POST', [...$authorization, 'Origin: https://example.invalid']);

    expect($unauthenticated['status'])->toBe(401);
    expect($authenticated['status'])->toBe(405);
    expect(implode("\n", $authenticated['headers']))->toContain('Allow: POST');
    expect($foreignOrigin['status'])->toBe(403);
});

it('initialise un client MCP authentifié et limite ses outils au rôle de l’assistant', function () {
    $assistant = $this->tool('create_agent', ['name' => 'Ada', 'role' => 'Assister sur le moteur'])['agent_id'];
    $token = $this->app->store->change(fn (&$state) => $this->view->act($state, 'token', ['agent' => $assistant]));
    $authorization = ['Authorization: Bearer '.$token];
    $rpc = function (string $method, array $params = []) use ($authorization): array {
        return $this->http->json('/mcp', 'POST', $authorization, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ]);
    };

    $initialization = $rpc('initialize', ['protocolVersion' => '2025-11-25']);
    $names = array_column($rpc('tools/list')['result']['tools'], 'name');
    $usage = $rpc('tools/call', ['name' => 'get_usage', 'arguments' => (object) []]);

    expect($initialization['result']['capabilities'])->toHaveKey('tools');
    expect($names)->toContain('get_usage')->not->toContain('create_agent', 'delete_agent', 'delete_room', 'delete_project',
        'list_deleted_agents', 'list_deleted_rooms', 'list_deleted_projects');
    expect($usage['result']['content'][0])->toHaveKey('text');

    $this->tool('delete_agent', ['id' => $assistant]);

    $response = $this->http->request('/mcp', 'POST', $authorization, [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
    ]);
    expect($response['status'])->toBe(403);
});
