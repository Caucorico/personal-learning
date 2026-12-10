<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\Workspace;
use Atelier\Bootstrap;
use Symfony\Component\HttpFoundation\{JsonResponse,Request,Response};
use Throwable;

final class Mcp
{
    private const VERSIONS = ['2025-11-25','2025-06-18','2025-03-26'];

    public static function handle(Bootstrap $app, Request $request): Response
    {
        $auth = $request->headers->get('Authorization','');
        if (!str_starts_with($auth,'Bearer ')) {
            return new Response('',401,['WWW-Authenticate'=>'Bearer']);
        }
        $token = substr($auth,7);
        $owner = getenv('MCP_TOKEN') ?: '';
        if ($token === '') {
            return new Response('',403);
        }
        $agent = 'master';
        if ($owner === '' || !hash_equals($owner,$token)) {
            $state = $app->store->read();
            $agent = array_search(hash('sha256',$token),$state['agent_tokens'] ?? [],true);
            if ($agent === false || !isset(Workspace::active($state['agents'])[$agent])) {
                return new Response('',403);
            }
        }
        if (!$request->isMethod('POST')) {
            return new Response('',405,['Allow'=>'POST']);
        }
        $version = $request->headers->get('MCP-Protocol-Version');
        if ($version !== null && !in_array($version,self::VERSIONS,true)) {
            return new Response('Version MCP non prise en charge.',400);
        }
        $id = null;
        $error = static fn($code,$message,$id,$status=200)=>new JsonResponse(['jsonrpc'=>'2.0','id'=>$id,'error'=>compact('code','message')],$status);
        try {
            $body = json_decode($request->getContent(),true,128,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $error(-32700,'JSON invalide',null,400);
        }
        if (!is_array($body) || ($body['jsonrpc'] ?? '') !== '2.0' || !is_string($body['method'] ?? null)) {
            return $error(-32600,'Requête JSON-RPC invalide',null,400);
        }
        $id = $body['id'] ?? null;
        $method = $body['method'];
        if (!array_key_exists('id',$body)) {
            return new Response('',202);
        }
        $params = $body['params'] ?? [];
        try {
            $result = match ($method) {
                'initialize'=>['protocolVersion'=>in_array($params['protocolVersion'] ?? '',self::VERSIONS,true) ? $params['protocolVersion'] : self::VERSIONS[0],
                    'capabilities'=>['tools'=>(object)[]],'serverInfo'=>['name'=>'atelier-personnel','version'=>'0.1.0']],
                'ping'=>(object)[],
                'tools/list'=>['tools'=>array_values($app->tools->definitions($agent))],
                'tools/call'=>self::call($app,$agent,$params,$id),
                default=>null,
            };
            if ($result === null) {
                return $error(-32601,'Méthode inconnue',$id);
            }
            return new JsonResponse(compact('id','result') + ['jsonrpc'=>'2.0']);
        } catch (\DomainException|\TypeError $e) {
            return $error(-32602,$e->getMessage(),$id);
        }
    }

    private static function call(Bootstrap $app, string $agent, array $params, mixed $requestId): array
    {
        $name = $params['name'] ?? '';
        if (!is_string($name)) {
            throw new \DomainException('Outil inconnu.');
        }
        $allowed = isset($app->tools->definitions($agent)[$name]);
        try {
            $result = $app->tools->invoke($app->store,$agent,$name,$params['arguments'] ?? [],'MCP',
                ['call_id'=>is_scalar($requestId) ? $requestId : null],refusal:$allowed ? null : 'Outil inconnu.');
            return ['content'=>[['type'=>'text','text'=>json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]]];
        } catch (\DomainException|\TypeError $e) {
            if (!$allowed) {
                throw $e;
            }
            return ['isError'=>true,'content'=>[['type'=>'text','text'=>$e->getMessage()]]];
        }
    }
}
