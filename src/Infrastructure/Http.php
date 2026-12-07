<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use RuntimeException;

final class Http
{
    /** No redirects with provider credentials. Never include request headers or URLs in exceptions. */
    public static function json(string $url, array $headers, array $payload): array
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $context = stream_context_create(['http'=>[
            'method'=>'POST','header'=>implode("\r\n", array_merge(['Content-Type: application/json'], $headers)),
            'content'=>$body,'timeout'=>65,'follow_location'=>0,'ignore_errors'=>true,
        ]]);
        $result = @file_get_contents($url, false, $context);
        $status = $http_response_header[0] ?? '';
        preg_match('~^HTTP/\S+ (\d{3})~', $status, $match);
        $code = (int)($match[1] ?? 0);
        if ($result === false || $code < 200 || $code >= 300) {
            throw new RuntimeException('Appel distant non confirmé.'.($code ? ' HTTP '.$code : ''), $code);
        }
        return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    }
}
