<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use DomainException;
use PDO;

final class WebUsers
{
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$dXdqT0tsRW1iMVZMUUMxWQ$RTsBCg8rv/oIXlQnQHdmnjsGdY5V+f8Zmi9XW8+JVvY';
    public const LOGIN_WINDOW = 60;
    private const MAX_ATTEMPTS = 10;

    private ?PDO $connection = null;

    public function __construct(private string $dsn, private string $user, #[\SensitiveParameter] private string $password) {}

    public function create(string $username, #[\SensitiveParameter] string $password): string
    {
        $username = strtolower(trim($username));
        if (!self::validUsername($username)) {
            throw new DomainException('Utilise 3 à 64 lettres ASCII, chiffres, points, tirets ou underscores, en commençant par une lettre ou un chiffre.');
        }
        if (strlen($password) > 1024 || mb_strlen($password, 'UTF-8') < 15) {
            throw new DomainException('Le mot de passe doit contenir au moins 15 caractères et au plus 1 024 octets.');
        }

        $statement = $this->db()->prepare('INSERT INTO web_users (username, password_hash) VALUES (?, ?) ON CONFLICT (username) DO NOTHING');
        $statement->execute([$username, password_hash($password, PASSWORD_ARGON2ID)]);
        if ($statement->rowCount() === 0) {
            throw new DomainException('Cet identifiant existe déjà.');
        }

        return $username;
    }

    public function allowLoginAttempt(): bool
    {
        // The web interface is local, so all browser sessions share this limit.
        $statement = $this->db()->prepare(<<<'SQL'
            UPDATE web_login_limit
            SET attempts = CASE WHEN expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE attempts + 1 END,
                expires_at = CASE WHEN expires_at <= CURRENT_TIMESTAMP THEN CURRENT_TIMESTAMP + CAST(? AS integer) * INTERVAL '1 second' ELSE expires_at END
            WHERE singleton AND (expires_at <= CURRENT_TIMESTAMP OR attempts < ?)
            RETURNING attempts
            SQL);
        $statement->execute([self::LOGIN_WINDOW, self::MAX_ATTEMPTS]);

        return $statement->fetchColumn() !== false;
    }

    public function authenticate(string $username, #[\SensitiveParameter] string $password): ?int
    {
        if ($password === '' || strlen($password) > 1024) {
            return null;
        }

        $username = strtolower(trim($username));
        $account = false;
        if (self::validUsername($username)) {
            $statement = $this->db()->prepare('SELECT id, password_hash FROM web_users WHERE username = ?');
            $statement->execute([$username]);
            $account = $statement->fetch(PDO::FETCH_ASSOC);
        }

        return password_verify($password, $account['password_hash'] ?? self::DUMMY_HASH) && $account
            ? (int) $account['id']
            : null;
    }

    public function username(int $id): ?string
    {
        $statement = $this->db()->prepare('SELECT username FROM web_users WHERE id = ?');
        $statement->execute([$id]);
        $username = $statement->fetchColumn();

        return $username === false ? null : $username;
    }

    private static function validUsername(string $username): bool
    {
        return preg_match('/\A[a-z0-9][a-z0-9._-]{2,63}\z/', $username) === 1;
    }

    private function db(): PDO
    {
        return $this->connection ??= new PDO($this->dsn, $this->user, $this->password, [PDO::ATTR_EMULATE_PREPARES => false]);
    }
}
