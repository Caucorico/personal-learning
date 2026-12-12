<?php
declare(strict_types=1);

use Atelier\Infrastructure\ModelDiscovery;

it('lit les trois catalogues avec la clé de la connexion et suit la pagination Anthropic', function () {
    $responses = [
        'https://api.openai.com/v1/models' => ['data'=>[['id'=>'fixture-openai']]],
        'https://api.mistral.ai/v1/models' => [['id'=>'fixture-mistral', 'aliases'=>['fixture-latest'],
            'max_context_length'=>32000, 'capabilities'=>['function_calling'=>true]]],
        'https://api.anthropic.com/v1/models?limit=100' => [
            'data'=>[['id'=>'fixture-claude-1','max_input_tokens'=>200000,'max_tokens'=>64000]],
            'has_more'=>true,'last_id'=>'cursor/page',
        ],
        'https://api.anthropic.com/v1/models?limit=100&after_id=cursor%2Fpage' => ['data'=>[['id'=>'fixture-claude-2']]],
    ];
    $headers = [];
    $discovery = new ModelDiscovery(static function (string $url, array $requestHeaders) use ($responses, &$headers): array {
        $headers[$url] = $requestHeaders;
        return $responses[$url];
    });

    expect(array_column($discovery->discover('openai','test-openai'), 'id'))->toBe(['fixture-openai']);
    $mistral = $discovery->discover('mistral','test-mistral');
    expect(array_column($mistral, 'id'))->toBe(['fixture-latest','fixture-mistral'])
        ->and($mistral[0]['supports_tools'])->toBeTrue();
    $claude = $discovery->discover('anthropic','test-anthropic');
    expect(array_column($claude, 'id'))->toBe(['fixture-claude-1','fixture-claude-2'])
        ->and($claude[0]['context'])->toBe(200000)->and($claude[0]['max_output'])->toBe(64000);
    expect($headers['https://api.openai.com/v1/models'])->toContain('Authorization: Bearer test-openai')
        ->and($headers['https://api.mistral.ai/v1/models'])->toContain('Authorization: Bearer test-mistral')
        ->and($headers['https://api.anthropic.com/v1/models?limit=100&after_id=cursor%2Fpage'])->toContain('x-api-key: test-anthropic');
});
