<?php
declare(strict_types=1);

use Atelier\Infrastructure\{ClaudeModel,ResponsesModel};

beforeEach(function () {
    $this->schema = [
        'name' => 'get_usage',
        'description' => 'Budget',
        'inputSchema' => ['type' => 'object', 'properties' => (object) []],
    ];
    $this->config = ['name' => 'modele-fixture', 'output' => 256];
    $this->history = [['role' => 'user', 'content' => 'Budget ?']];
    $this->bodies = [];
    $this->trace = function (string $part, string $body): void {
        $this->bodies[$part] = $body;
    };
});

it('envoie le prompt et conserve la réponse du fournisseur Responses', function (string $base) {
    $response = '{"id":"rep-1","metadata":{},"output":[{"type":"function_call","call_id":"abc","name":"get_usage","arguments":"{}"}],"usage":{"input_tokens":15,"output_tokens":3}}';
    $model = new ResponsesModel($base, 'test', function ($url, $headers, $raw) use ($base, $response) {
        $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        expect($url)->toBe($base.'/responses');
        expect($body['store'])->toBeFalse();
        expect($body['max_output_tokens'])->toBe(256);
        expect($body['tools'][0]['name'])->toBe('get_usage');
        expect($body['instructions'])->toBe('Master');
        expect($body['input'][0]['content'])->toBe('Budget ?');
        expect($this->bodies['request'])->toBe($raw);

        return [200, $response];
    });

    $result = $model->respond($this->config, 'Master', $this->history, [$this->schema], $this->trace);

    expect($result['calls'][0]['name'])->toBe('get_usage');
    expect($result['counts']['input'])->toBe(15);
    expect($model->result('abc', '{}')['call_id'])->toBe('abc');
    expect($this->bodies['response'])->toBe($response);
})->with([
    'OpenAI' => ['https://api.openai.com/v1'],
    'Mistral' => ['https://api.mistral.ai/v1'],
]);

it('regroupe les résultats d’outils Claude et compte les tokens issus du cache', function () {
    $response = '{"id":"claude-1","stop_reason":"end_turn","content":[{"type":"text","text":"Reçu"}],"usage":{"input_tokens":15,"cache_read_input_tokens":8,"output_tokens":3}}';
    $model = new ClaudeModel('test', function ($url, $headers, $raw) use ($response) {
        $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $last = end($body['messages']);

        expect($this->bodies['request'])->toBe($raw);
        expect($last['role'])->toBe('user');
        expect($last['content'])->toHaveCount(2);
        expect($body['tools'][0]['input_schema']['type'])->toBe('object');

        return [200, $response];
    });
    $history = [...$this->history, [
        'role' => 'assistant',
        'content' => [
            ['type' => 'tool_use', 'id' => 'a', 'name' => 'get_usage', 'input' => (object) []],
            ['type' => 'tool_use', 'id' => 'b', 'name' => 'get_usage', 'input' => (object) []],
        ],
    ], $model->result('a', '{}'), $model->result('b', '{}')];

    $result = $model->respond($this->config, 'Master', $history, [$this->schema], $this->trace);

    expect($result['text'])->toBe('Reçu');
    expect($result['counts'])->toBe(['input' => 23, 'output' => 3]);
    expect($this->bodies['response'])->toBe($response);
});

it('conserve le corps d’une erreur Claude en masquant la clé', function () {
    $key = 'fixture-private-key';
    $model = new ClaudeModel($key, static fn () => [401, '{"error":"invalid key fixture-private-key"}']);

    expect(fn () => $model->respond($this->config, 'Master', $this->history, [$this->schema], $this->trace))
        ->toThrow(static function (RuntimeException $error) {
            expect($error->getCode())->toBe(401);
        });

    expect($this->bodies['response'])->toContain('invalid key');
    expect(implode('', $this->bodies))->not->toContain($key);
});

it('conserve le corps Responses lorsqu’il ne contient pas de JSON lisible', function (string $response) {
    $model = new ResponsesModel('https://fixture.invalid', 'test', static fn () => [200, $response]);

    expect(fn () => $model->respond($this->config, 'Master', $this->history, [$this->schema], $this->trace))
        ->toThrow(JsonException::class);
    expect($this->bodies['response'])->toBe($response);
})->with([
    'HTML' => ['<html>Indisponible</html>'],
    'corps vide' => [''],
]);
