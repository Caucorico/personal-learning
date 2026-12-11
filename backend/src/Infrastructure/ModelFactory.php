<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Port\Model;
use DomainException;

final class ModelFactory
{
    public function __construct(private array $keys) {}

    public function __invoke(string $provider): Model
    {
        if ($provider === 'local') {
            return new LocalModel();
        }
        $key = ($this->keys[$provider] ?? '') ?: throw new DomainException('Clé du fournisseur absente.');

        return match ($provider) {
            'openai' => new ResponsesModel('https://api.openai.com/v1', $key),
            'mistral' => new ResponsesModel('https://api.mistral.ai/v1', $key),
            'anthropic' => new ClaudeModel($key),
            default => throw new DomainException('Fournisseur inconnu.'),
        };
    }
}
