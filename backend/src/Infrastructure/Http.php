<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use RuntimeException;

final class Http
{
    /** No redirects with provider credentials. Never include request headers or URLs in exceptions. */
    public static function json(string $url, array $headers, array $payload, ?\Closure $trace = null, ?\Closure $transport = null): array
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $trace?->__invoke('request',$body);
        [$code,$result] = ($transport ?? self::post(...))($url,$headers,$body);
        $success = $code >= 200 && $code < 300;
        if ($trace !== null && is_string($result)) {
            $logged = $result;
            if (!$success) {
                // Some authentication errors echo the submitted API key in the response body.
                foreach ($headers as $header) {
                    if (preg_match('/^(?:Authorization:\s*Bearer|x-api-key:)\s+(\S+)$/i',$header,$match)) {
                        $logged = str_replace($match[1],'[clé masquée]',$logged);
                    }
                }
            }
            $trace('response',$logged);
        }
        if ($result === false || !$success) {
            throw new RuntimeException('Appel distant non confirmé.'.($code ? ' HTTP '.$code : ''), $code);
        }
        return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function getJson(string $url, array $headers): array
    {
        [$code, $body] = self::request($url, $headers, null);
        if ($body === false || $code < 200 || $code >= 300) {
            throw new RuntimeException('Liste distante indisponible.'.($code ? ' HTTP '.$code : ''), $code);
        }
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function post(string $url, array $headers, string $body): array
    {
        return self::request($url, array_merge(['Content-Type: application/json'], $headers), $body);
    }

    private static function request(string $url, array $headers, ?string $body): array
    {
        $context = stream_context_create(['http'=>[
            'method'=>$body === null ? 'GET' : 'POST','header'=>implode("\r\n", $headers),
            'timeout'=>$body === null ? 12 : 65,'follow_location'=>0,'ignore_errors'=>true,
        ] + ($body === null ? [] : ['content'=>$body])]);
        $result = @file_get_contents($url, false, $context);
        $status = $http_response_header[0] ?? '';
        preg_match('~^HTTP/\S+ (\d{3})~', $status, $match);
        return [(int)($match[1] ?? 0),$result];
    }
}
