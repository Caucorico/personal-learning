<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class Catalog
{
    public readonly array $models;

    public function __construct(string $json)
    {
        $models = ['local'=>['provider'=>'local','name'=>'Simulateur local','context'=>32000,'output'=>1000,'input_rate'=>0,'output_rate'=>0]];
        foreach (json_decode($json, true, 32, JSON_THROW_ON_ERROR) as $entry) {
            $provider = $entry['provider'] ?? '';
            if (!in_array($provider, ['openai','anthropic','mistral'], true)) {
                throw new DomainException('Fournisseur inconnu dans MODEL_CATALOG.');
            }
            $name = Workspace::text($entry['model'] ?? '', 100);
            $context = filter_var($entry['context'] ?? null, FILTER_VALIDATE_INT);
            $output = filter_var($entry['max_output'] ?? null, FILTER_VALIDATE_INT);
            if (!$output || !$context || $output < 1 || $output >= $context || $context > 16000000) {
                throw new DomainException('Fenêtre ou limite de sortie invalide.');
            }
            $models[$provider.'/'.$name] = compact('provider','name','context','output') + [
                'input_rate'=>self::money($entry['input_usd_per_million'] ?? ''),
                'output_rate'=>self::money($entry['output_usd_per_million'] ?? ''),
            ];
            if (!$models[$provider.'/'.$name]['input_rate'] || !$models[$provider.'/'.$name]['output_rate']) {
                throw new DomainException('Un modèle distant exige deux tarifs positifs.');
            }
        }
        $this->models = $models;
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
