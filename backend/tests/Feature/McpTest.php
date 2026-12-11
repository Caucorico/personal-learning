<?php
declare(strict_types=1);

use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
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
