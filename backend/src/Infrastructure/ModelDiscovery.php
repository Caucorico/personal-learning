<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Closure;
use DomainException;
use JsonException;
use RuntimeException;
use TypeError;

final class ModelDiscovery
{
    public function __construct(private ?Closure $get = null) {}

    public function discover(string $provider, #[\SensitiveParameter] string $key): array
    {
        $anthropic = $provider === 'anthropic';
        $root = ModelFactory::BASE_URLS[$provider].'/models';
        $headers = ['Authorization: Bearer '.$key];
        if ($anthropic) {
            $headers = ['x-api-key: '.$key, 'anthropic-version: 2026-10-21'];
        }
        $get = $this->get ?? Http::getJson(...);
        $models = $cursors = [];
        $cursor = null;
        try {
            do {
                $query = $anthropic ? ['limit'=>100] : [];
                if ($cursor !== null) {
                    $query['after_id'] = $cursor;
                }
                $page = $get($root.($query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''), $headers);
                $rows = $page['data'] ?? ($provider === 'mistral' && array_is_list($page) ? $page : null);
                if (!is_array($rows)) {
                    throw new RuntimeException('Réponse de catalogue illisible.');
                }
                foreach ($rows as $row) {
                    $this->addModel($models, $provider, $row);
                }
                $cursor = null;
                if ($anthropic && ($page['has_more'] ?? false)) {
                    $cursor = $page['last_id'] ?? '';
                    if (!is_string($cursor) || $cursor === '' || isset($cursors[$cursor])) {
                        throw new RuntimeException('Pagination du catalogue illisible.');
                    }
                    $cursors[$cursor] = true;
                }
            } while ($cursor !== null);
        } catch (RuntimeException|JsonException|TypeError $error) {
            $status = $error->getCode();
            throw new DomainException('Impossible de récupérer les modèles de cette connexion.'
                .($status >= 400 && $status <= 599 ? ' HTTP '.$status.'.' : ''));
        }
        ksort($models, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values($models);
    }

    private function addModel(array &$models, string $provider, array $row): void
    {
        $id = $row['id'] ?? '';
        if (!is_string($id) || $id === '' || strlen($id) > 200 || ($row['archived'] ?? false)) {
            return;
        }
        $supportsTools = $provider === 'mistral' ? ($row['capabilities']['function_calling'] ?? null) : null;
        $context = $row['max_context_length'] ?? $row['max_input_tokens'] ?? null;
        $maxOutput = $row['max_tokens'] ?? null;
        $candidates = [$id];
        if ($provider === 'mistral' && is_array($row['aliases'] ?? null)) {
            $candidates = array_merge($candidates, $row['aliases']);
        }
        foreach ($candidates as $name) {
            if (is_string($name) && $name !== '' && strlen($name) <= 200) {
                $models[$name] = ['id'=>$name, 'context'=>$context, 'max_output'=>$maxOutput, 'supports_tools'=>$supportsTools];
            }
        }
    }
}
