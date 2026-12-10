<?php
declare(strict_types=1);

use Atelier\Infrastructure\Mcp;
use Symfony\Component\HttpFoundation\Request;

it('rejette un appel MCP sans authentification', function () {
    $response = Mcp::handle($this->app, Request::create('/mcp', 'POST'));

    expect($response->getStatusCode())->toBe(401);
});

it('initialise un client MCP authentifié et limite ses outils au rôle de l’assistant', function () {
    $assistant = $this->tool('create_agent', ['name' => 'Ada', 'role' => 'Assister sur le moteur'])['agent_id'];
    $token = $this->app->store->change(fn (&$state) => $this->view->act($state, 'token', ['agent' => $assistant]));
    $rpc = function (string $method, array $params = []) use ($token): array {
        $request = Request::create('/mcp', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ], JSON_THROW_ON_ERROR));

        return json_decode(Mcp::handle($this->app, $request)->getContent(), true, 512, JSON_THROW_ON_ERROR);
    };

    $initialization = $rpc('initialize', ['protocolVersion' => '2025-11-25']);
    $names = array_column($rpc('tools/list')['result']['tools'], 'name');
    $usage = $rpc('tools/call', ['name' => 'get_usage', 'arguments' => (object) []]);

    expect($initialization['result']['capabilities'])->toHaveKey('tools');
    expect($names)->toContain('get_usage')->not->toContain('create_agent', 'delete_agent', 'delete_room', 'delete_project',
        'list_deleted_agents', 'list_deleted_rooms', 'list_deleted_projects');
    expect($usage['result']['content'][0])->toHaveKey('text');

    $this->tool('delete_agent', ['id' => $assistant]);

    $request = Request::create('/mcp', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], json_encode([
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
    ], JSON_THROW_ON_ERROR));
    expect(Mcp::handle($this->app, $request)->getStatusCode())->toBe(403);
});
