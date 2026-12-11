<?php
declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

final class HttpServer
{
    private const STREAMS = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ];

    private string $address;
    private array $environment;
    private ?array $csrfHeaders = null;
    /** @var resource */
    private $process;

    public function __construct(string $directory)
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Impossible de réserver un port HTTP.');
        }
        $this->address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->environment = [
            'APP_DATA' => $directory,
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'MODEL_CATALOG' => '[]',
            'TELEGRAM_CHAT_ID' => '',
            'TELEGRAM_BOT_TOKEN' => '',
            'MCP_TOKEN' => 'http-test-only',
        ] + getenv();
        $log = $directory.'/http-server.log';
        $this->process = $this->start([
            PHP_BINARY, '-d', 'session.save_path='.$directory, '-S', $this->address, '-t', 'public', 'public/index.php',
        ], [2 => ['file', $log, 'w']] + self::STREAMS);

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

    public function request(string $path, string $method = 'GET', array $headers = [], ?array $body = null): array
    {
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
        $this->csrfHeaders ??= $this->browserHeaders();

        return $this->json('/api/action', 'POST', $this->csrfHeaders, ['action' => $action, 'args' => $arguments]);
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
    }

    private function browserHeaders(): array
    {
        $page = $this->request('/');
        if (preg_match('/name="csrf" content="([^"]+)"/', $page['body'], $token) === 1) {
            foreach ($page['headers'] as $header) {
                if (preg_match('/^Set-Cookie: ([^;]+)/i', $header, $cookie) === 1) {
                    return ['Cookie: '.$cookie[1], 'X-CSRF-Token: '.$token[1]];
                }
            }
        }
        throw new RuntimeException('La page ne fournit pas de session web avec jeton CSRF.');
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
