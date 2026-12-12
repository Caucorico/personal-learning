<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Port\Model;
use DomainException;

final class ModelFactory
{
    public const BASE_URLS = [
        'openai'=>'https://api.openai.com/v1',
        'mistral'=>'https://api.mistral.ai/v1',
        'anthropic'=>'https://api.anthropic.com/v1',
    ];

    public function __construct(private ?ModelRegistry $registry = null) {}

    public function __invoke(string $provider, ?string $connectionId = null): Model
    {
        if ($provider === 'local') {
            return new LocalModel();
        }
        if ($connectionId === null || $this->registry === null) {
            throw new DomainException('Connexion du fournisseur absente.');
        }
        $credentials = $this->registry->credentials($connectionId);
        if ($credentials['provider'] !== $provider) {
            throw new DomainException('La connexion ne correspond pas au fournisseur du modèle.');
        }
        return $provider === 'anthropic'
            ? new ClaudeModel($credentials['key'])
            : new ResponsesModel(self::BASE_URLS[$provider], $credentials['key']);
    }
}
