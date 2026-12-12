<?php
declare(strict_types=1);

namespace Atelier\Application;

use Closure;
use DomainException;

final class Catalog
{
    public const PROVIDERS = ['openai','anthropic','mistral'];
    private const LOCAL = ['provider'=>'local','name'=>'Simulateur local','context'=>32000,'output'=>1000,
        'input_rate'=>0,'output_rate'=>0,'supports_tools'=>true,'enabled'=>true];

    public function __construct(private string $json = '[]', private ?Closure $storedModels = null) {}

    public function models(): array
    {
        return ['local'=>self::LOCAL] + ($this->storedModels === null ? self::environmentModels($this->json) : ($this->storedModels)());
    }

    public function available(string $id): array
    {
        $model = $this->models()[$id] ?? null;
        if ($model === null || !$model['enabled'] || !$model['supports_tools']) {
            throw new DomainException('Ce modèle est indisponible. Choisis un modèle actif compatible avec les appels d’outils.');
        }
        return $model;
    }

    public function delegationModels(): array
    {
        return array_filter($this->models(), static fn(array $model): bool =>
            $model['provider'] !== 'local' && $model['enabled'] && $model['supports_tools']);
    }

    public static function environmentModels(string $json): array
    {
        $models = [];
        foreach (json_decode($json, true, 32, JSON_THROW_ON_ERROR) as $entry) {
            $provider = $entry['provider'] ?? '';
            if (!in_array($provider, self::PROVIDERS, true)) {
                throw new DomainException('Fournisseur inconnu dans MODEL_CATALOG.');
            }
            $model = self::configuration($entry);
            $models[$provider.'/'.$model['name']] = ['provider'=>$provider,'enabled'=>true,'supports_tools'=>true] + $model;
        }
        return $models;
    }

    public static function configuration(array $entry): array
    {
        $name = Workspace::text($entry['model'] ?? '', 200);
        $context = filter_var($entry['context'] ?? null, FILTER_VALIDATE_INT);
        $output = filter_var($entry['max_output'] ?? null, FILTER_VALIDATE_INT);
        if (!$output || !$context || $output < 1 || $output >= $context || $context > 16000000) {
            throw new DomainException('Fenêtre ou limite de sortie invalide.');
        }
        $inputRate = self::money($entry['input_usd_per_million'] ?? '');
        $outputRate = self::money($entry['output_usd_per_million'] ?? '');
        if (!$inputRate || !$outputRate) {
            throw new DomainException('Un modèle distant exige deux tarifs positifs.');
        }
        return compact('name','context','output') + ['input_rate'=>$inputRate,'output_rate'=>$outputRate];
    }

    /** Integer microdollars. Accept decimal strings to avoid binary rounding in the ledger. */
    public static function money(mixed $amount): int
    {
        $value = str_replace(',', '.', trim((string)$amount));
        if (!preg_match('/^\d{1,5}(?:\.\d{1,6})?$/D', $value)) {
            throw new DomainException('Montant USD invalide (six décimales au maximum).');
        }
        [$whole,$fraction] = array_pad(explode('.', $value), 2, '');
        return (int)$whole * 1000000 + (int)str_pad($fraction, 6, '0');
    }
}
