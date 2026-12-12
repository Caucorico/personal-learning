<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\{Catalog, Workspace};
use DomainException;
use PDO;
use RuntimeException;
use Throwable;

final class ModelRegistry
{
    private ?PDO $connection = null;

    public function __construct(
        private string $dsn,
        private string $user,
        #[\SensitiveParameter] private string $password,
        #[\SensitiveParameter] private string $secret,
    ) {}

    public function connections(): array
    {
        return $this->db()->query('SELECT id, provider, name FROM model_connections ORDER BY provider, name, id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function models(): array
    {
        return $this->db()->query(<<<'SQL'
            SELECT m.id, m.name, m.connection_id, m.context, m.output, m.input_rate, m.output_rate,
                m.enabled, m.supports_tools, c.provider, c.name AS connection_name
            FROM catalog_models m JOIN model_connections c ON c.id = m.connection_id
            ORDER BY c.provider, c.name, m.name, m.id
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    public function saveConnection(array $input): array
    {
        $name = Workspace::text($input['name'] ?? null, 80);
        $key = $input['api_key'] ?? '';
        if (!isset($input['id'])) {
            $provider = $input['provider'] ?? '';
            if (!in_array($provider, Catalog::PROVIDERS, true)) {
                throw new DomainException('Fournisseur inconnu.');
            }
            $id = Workspace::id();
            $this->insertConnection($id, $provider, $name, $this->seal($id, $provider, $this->validateKey($key)));
            return compact('id', 'provider', 'name');
        }

        $id = Workspace::text($input['id'], 32);
        $row = $this->connection($id);
        $provider = $row['provider'];
        $encrypted = $key === '' ? null : $this->seal($id, $provider, $this->validateKey($key));
        $statement = $this->db()->prepare('UPDATE model_connections SET name = ?, encrypted_key = COALESCE(?, encrypted_key) WHERE id = ?');
        $statement->execute([$name, $encrypted, $id]);
        return compact('id', 'provider', 'name');
    }

    public function credentials(string $id): array
    {
        $row = $this->connection($id);
        $provider = $row['provider'];
        $data = sodium_base642bin($row['encrypted_key'], SODIUM_BASE64_VARIANT_ORIGINAL);
        $key = sodium_crypto_secretbox_open(substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->encryptionKey($id, $provider));
        if ($key === false) {
            throw new DomainException('Clé du fournisseur illisible. Enregistre-la à nouveau dans les réglages.');
        }
        return compact('provider', 'key');
    }

    public function saveModel(string $connectionId, array $input): string
    {
        $this->connection($connectionId);
        $model = Catalog::configuration($input);
        $supportsTools = ($input['supports_tools'] ?? false) === true;
        $enabled = ($input['enabled'] ?? false) === true;
        if ($enabled && !$supportsTools) {
            throw new DomainException('Un modèle actif doit prendre en charge les appels d’outils.');
        }
        return $this->insertModel('model-'.Workspace::id(), $connectionId, $model, $supportsTools, $enabled);
    }

    public function importEnvironment(array $models, #[\SensitiveParameter] array $keys): void
    {
        $database = $this->db();
        $database->beginTransaction();
        try {
            foreach ($keys as $provider=>$key) {
                if ($key === '') {
                    continue;
                }
                $id = 'env-'.$provider;
                $this->insertConnection($id, $provider, 'Connexion historique', $this->seal($id, $provider, $this->validateKey($key)));
                foreach ($models as $modelId=>$model) {
                    if ($model['provider'] === $provider) {
                        $this->insertModel($modelId, $id, $model, true, true, true);
                    }
                }
            }
            $database->commit();
        } catch (Throwable $error) {
            $database->rollBack();
            throw $error;
        }
    }

    private function connection(string $id): array
    {
        $statement = $this->db()->prepare('SELECT provider, encrypted_key FROM model_connections WHERE id = ?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: throw new DomainException('Connexion fournisseur inconnue.');
    }

    private function insertConnection(string $id, string $provider, string $name, string $encrypted): void
    {
        $statement = $this->db()->prepare('INSERT INTO model_connections (id, provider, name, encrypted_key) VALUES (?, ?, ?, ?) ON CONFLICT (id) DO NOTHING');
        $statement->execute([$id, $provider, $name, $encrypted]);
    }

    private function insertModel(string $id, string $connectionId, array $model, bool $supportsTools, bool $enabled, bool $legacy = false): string
    {
        $conflict = $legacy ? 'DO NOTHING' : <<<'SQL'
            DO UPDATE SET context = EXCLUDED.context, output = EXCLUDED.output,
                input_rate = EXCLUDED.input_rate, output_rate = EXCLUDED.output_rate,
                supports_tools = EXCLUDED.supports_tools, enabled = EXCLUDED.enabled
            SQL;
        $statement = $this->db()->prepare(<<<SQL
            INSERT INTO catalog_models (id, connection_id, name, context, output, input_rate, output_rate, supports_tools, enabled)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (connection_id, name) $conflict
            RETURNING id
            SQL);
        $statement->execute([$id, $connectionId, $model['name'], $model['context'], $model['output'],
            $model['input_rate'], $model['output_rate'], $supportsTools ? 'true' : 'false', $enabled ? 'true' : 'false']);
        return $statement->fetchColumn() ?: $id;
    }

    private function validateKey(#[\SensitiveParameter] mixed $value): string
    {
        $key = Workspace::text($value, 4096);
        if (!preg_match('/\A[\x21-\x7e]+\z/', $key)) {
            throw new DomainException('La clé API doit être sur une seule ligne et sans espaces.');
        }
        return $key;
    }

    private function seal(string $id, string $provider, #[\SensitiveParameter] string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return sodium_bin2base64($nonce.sodium_crypto_secretbox($key, $nonce, $this->encryptionKey($id, $provider)),
            SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    private function encryptionKey(string $id, string $provider): string
    {
        return hash_hkdf('sha256', $this->secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, "atelier/model-connections/$provider/$id");
    }

    private function db(): PDO
    {
        if ($this->dsn === '') {
            throw new RuntimeException('La base du catalogue de modèles est indisponible.');
        }
        return $this->connection ??= new PDO($this->dsn, $this->user, $this->password, [PDO::ATTR_EMULATE_PREPARES => false]);
    }
}
