<?php
declare(strict_types=1);

namespace Tests\Support;

use PDO;
use RuntimeException;
use Throwable;

final class HttpServer
{
    private const STREAMS = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ];

    private string $address;
    private array $environment;
    private PDO $database;
    private string $schema;
    private ?array $browserHeaders = null;
    /** @var resource */
    private $process;

    public function __construct(string $directory, array $environment = [])
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Impossible de réserver un port HTTP.');
        }
        $this->address = stream_socket_get_name($socket, false);
        fclose($socket);

        $dsn = getenv('ATELIER_DB_DSN');
        if ($dsn === false || $dsn === '') {
            throw new RuntimeException('Les tests HTTP requièrent la base PostgreSQL configurée dans Docker Compose.');
        }
        $this->database = new PDO($dsn, (string) getenv('ATELIER_DB_USER'), (string) getenv('ATELIER_DB_PASSWORD'));
        $this->schema = 'test_'.bin2hex(random_bytes(10));
        $this->database->exec('CREATE SCHEMA '.$this->schema);

        $this->environment = $environment + [
            'APP_DATA' => $directory,
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'PGOPTIONS' => '-c search_path='.$this->schema,
            'MODEL_CATALOG' => '[]',
            'TELEGRAM_CHAT_ID' => '',
            'TELEGRAM_BOT_TOKEN' => '',
            'MCP_TOKEN' => 'http-test-only',
        ] + getenv();
        $log = $directory.'/http-server.log';
        try {
            $this->database->exec('SET search_path TO '.$this->schema);
            $migrationLog = $directory.'/migrations.log';
            $migrationOutput = ['file', $migrationLog, 'a'];
            $migration = $this->start(
                [PHP_BINARY, 'vendor/bin/doctrine-migrations', 'migrate', '--no-interaction'],
                [1 => $migrationOutput, 2 => $migrationOutput] + self::STREAMS,
            );
            if (proc_close($migration) !== 0) {
                throw new RuntimeException('Les migrations de test ont échoué. '.trim(file_get_contents($migrationLog)));
            }
            $this->process = $this->start([
                PHP_BINARY, '-d', 'session.save_path='.$directory, '-S', $this->address, '-t', 'public', 'public/index.php',
            ], [2 => ['file', $log, 'w']] + self::STREAMS);
        } catch (Throwable $error) {
            $this->dropSchema();
            throw $error;
        }

        for ($attempt = 0; $attempt < 80; ++$attempt) {
            $output = file_get_contents($log);
            if (str_contains($output, 'Development Server (http://'.$this->address.') started')) {
                return;
            }
            if (!proc_get_status($this->process)['running']) {
                break;
            }
            usleep(30000);
        }

        $this->stop();
        throw new RuntimeException('Le serveur HTTP de test n’a pas démarré. '.trim($output));
    }

    public function request(string $path, string $method = 'GET', array $headers = [], ?array $body = null, bool $authenticate = true): array
    {
        if ($authenticate && str_starts_with($path, '/api/')) {
            $this->browserHeaders ??= $this->login();
            $headers[] = $this->browserHeaders[0];
        }

        $context = stream_context_create(['http' => [
            'method' => $method,
            'timeout' => 3,
            'ignore_errors' => true,
            'header' => implode("\r\n", ['Content-Type: application/json', ...$headers]),
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        ]]);
        $content = @file_get_contents('http://'.$this->address.$path, false, $context);
        if ($content === false) {
            throw new RuntimeException('Pas de réponse HTTP pour '.$path.'.');
        }
        $responseHeaders = $http_response_header ?? [];
        $status = (int) (explode(' ', $responseHeaders[0] ?? '', 3)[1] ?? 0);

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $content];
    }

    public function json(string $path, string $method = 'GET', array $headers = [], ?array $body = null): array
    {
        $response = $this->request($path, $method, $headers, $body);
        return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    public function action(string $action, array $arguments): array
    {
        return $this->browserPost('/api/action', ['action' => $action, 'args' => $arguments]);
    }

    public function browserPost(string $path, array $body): array
    {
        $this->browserHeaders ??= $this->login();

        return $this->json($path, 'POST', [$this->browserHeaders[1]], $body);
    }

    public function rpc(string $tool, ?array $arguments = null, int $id = 1): array
    {
        $params = ['name' => $tool];
        if ($arguments !== null) {
            $params['arguments'] = $arguments;
        }
        return $this->json('/mcp', 'POST', ['Authorization: Bearer http-test-only'], [
            'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => $params,
        ]);
    }

    public function console(string ...$arguments): int
    {
        return proc_close($this->start([PHP_BINARY, 'bin/console', ...$arguments]));
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        $this->dropSchema();
    }

    public function createUser(string $username, string $password): void
    {
        $statement = $this->database->prepare('INSERT INTO web_users (username, password_hash) VALUES (?, ?)');
        $statement->execute([$username, password_hash($password, PASSWORD_ARGON2ID)]);
    }

    public static function cookie(array $response): string
    {
        foreach (array_reverse($response['headers']) as $header) {
            if (preg_match('/^Set-Cookie: (ATELIERSESSID=[^;]+)/i', $header, $cookie) === 1) {
                return 'Cookie: '.$cookie[1];
            }
        }
        throw new RuntimeException('La réponse ne fournit pas de cookie de session web.');
    }

    public static function csrf(array $response): string
    {
        if (preg_match('/name="csrf" content="([^"]+)"/', $response['body'], $token) !== 1) {
            throw new RuntimeException('La page ne fournit pas de jeton CSRF.');
        }

        return 'X-CSRF-Token: '.$token[1];
    }

    private function login(): array
    {
        $username = 'pest';
        $password = 'identifiants de test locaux';
        $this->createUser($username, $password);
        $page = $this->request('/');
        $login = $this->request('/auth/login', 'POST', [self::cookie($page), self::csrf($page)], compact('username', 'password'));
        if ($login['status'] !== 200) {
            throw new RuntimeException('La connexion web de test a échoué. '.$login['body']);
        }
        $cookie = self::cookie($login);

        return [$cookie, self::csrf($this->request('/', headers: [$cookie]))];
    }

    private function dropSchema(): void
    {
        $this->database->exec('DROP SCHEMA '.$this->schema.' CASCADE');
    }

    /** @return resource */
    private function start(array $command, array $streams = self::STREAMS)
    {
        $process = proc_open($command, $streams, $pipes, dirname(__DIR__, 2), $this->environment);
        if ($process === false) {
            throw new RuntimeException('Impossible de démarrer le processus de test.');
        }
        return $process;
    }
}
