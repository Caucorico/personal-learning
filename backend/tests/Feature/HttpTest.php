<?php
declare(strict_types=1);

use Atelier\Application\Workspace;
use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('sert la page française, la session et le bundle React', function () {
    $page = $this->http->request('/');
    $asset = $this->http->request('/app.js');

    expect($page['status'])->toBe(200);
    expect($page['body'])->toContain('Atelier personnel', 'id="atelier-root"', 'src="/app.js"');
    expect($page['body'])->toMatch('/name="csrf" content="[^"]+"/');
    expect(implode("\n", $page['headers']))->toContain('Set-Cookie:');
    expect($asset['status'])->toBe(200);
    expect($asset['body'])->toContain('atelier-root', 'react-dom');
    expect(implode("\n", $asset['headers']))->toContain('application/javascript');
});

it('refuse une action sans jeton CSRF et une origine étrangère', function () {
    $missingCsrf = $this->http->request('/api/action', 'POST', [], ['action' => 'wake']);
    $foreignOrigin = $this->http->request('/api/state', 'GET', ['Origin: https://example.invalid']);

    expect($missingCsrf['status'])->toBe(403);
    expect($foreignOrigin['status'])->toBe(403);
});

it('déduplique le renvoi d’un message et exécute la conversation avec le worker local', function () {
    $message = ['room' => 'general', 'text' => 'Consulter mon agenda', 'request_id' => 'test-retry'];
    $first = $this->http->action('message', $message);
    $retry = $this->http->action('message', $message);

    expect($first)->toHaveKey('result');
    expect($retry)->toBe($first);
    expect($this->http->console('atelier:work', '--once'))->toBe(0);

    $state = $this->http->json('/api/state');
    expect(array_column($state['messages'], 'author'))->toBe(['user', 'master']);
    expect($state['budget']['cost'])->toBe(0);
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
    $finished = $this->http->json('/api/events?kind=fin&job='.$latest['details']['job'])['items'][0]['details'];
    expect($finished['job_cost'])->toBe(0);
    expect($finished['unpriced_calls'])->toBe(0);
    expect($journal['body'])->not->toContain('Consulter mon agenda');
    expect($prompt['messages'])->toHaveCount(2);
    expect($prompt['messages'][1]['id'])->toBe('agenda');
    expect($reply['text'])->toBe($state['messages'][1]['text']);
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
});

it('expose une leçon par HTTP et le budget par MCP', function () {
    $lesson = $this->http->json('/api/program?lesson=L001');
    $response = $this->http->rpc('get_usage', id: 2);

    expect($lesson['source']['titre'])->toBe('Sécurité 5 V');
    expect($response['result']['content'][0])->toHaveKey('text');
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
