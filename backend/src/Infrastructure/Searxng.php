<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Port\WebSearch;
use DomainException;
use JsonException;
use RuntimeException;
use TypeError;

final class Searxng implements WebSearch
{
    private const MAX_RESULTS = 5;

    public function __construct(private string $url) {}

    public function isConfigured(): bool
    {
        return trim($this->url) !== '';
    }

    public function search(string $query, ?string $language): array
    {
        $params = ['q'=>$query,'format'=>'json','categories'=>'general'];
        if ($language !== null) {
            $params['language'] = $language;
        }
        $url = rtrim(trim($this->url),'/').'/search?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        try {
            $response = Http::getJson($url,['Accept: application/json']);
        } catch (RuntimeException|JsonException|TypeError $error) {
            throw new DomainException('La recherche Web est temporairement indisponible.',0,$error);
        }
        if (!is_array($response['results'] ?? null)) {
            throw new DomainException('SearXNG a renvoyé une réponse de recherche inattendue.');
        }

        $results = [];
        foreach ($response['results'] as $entry) {
            $link = $entry['url'] ?? null;
            if (!is_string($link) || !preg_match('~^https?://[^\s]+$~iD',$link)) {
                continue;
            }
            $results[] = [
                'title'=>self::excerpt($entry['title'] ?? null,200),
                'url'=>$link,
                'snippet'=>self::excerpt($entry['content'] ?? null,400),
            ];
            if (count($results) === self::MAX_RESULTS) {
                break;
            }
        }
        return ['results'=>$results,'partial'=>!empty($response['unresponsive_engines'])];
    }

    private static function excerpt(mixed $value, int $length): string
    {
        return is_string($value) ? mb_substr(trim($value),0,$length) : '';
    }
}
