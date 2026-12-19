<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Port\Model;
use RuntimeException;

final class ResponsesModel implements Model
{
    public function __construct(private string $base, private string $key, private ?\Closure $post = null) {}

    public function respond(array $config, string $system, array $history, array $tools, ?\Closure $trace = null): array
    {
        $functions = [];
        foreach ($tools as $t) {
            $functions[] = ['type'=>'function','name'=>$t['name'],'description'=>$t['description'],'parameters'=>$t['inputSchema'],'strict'=>false];
        }
        $r = Http::json($this->base.'/responses', ['Authorization: Bearer '.$this->key], [
            'model'=>$config['name'],'instructions'=>$system,'input'=>$history,'tools'=>$functions,
            'max_output_tokens'=>$config['output'],'store'=>false,
        ],$trace,$this->post);
        $counts = isset($r['usage']['input_tokens'],$r['usage']['output_tokens']) ? [
            'input'=>$r['usage']['input_tokens'],'output'=>$r['usage']['output_tokens'],
        ] : null;
        if (($r['status'] ?? null) === 'incomplete' && ($r['incomplete_details']['reason'] ?? null) === 'max_output_tokens') {
            return ['text'=>'','calls'=>[],'items'=>[],'counts'=>$counts,'completed'=>false,'output_limit_reached'=>true];
        }
        if (!isset($r['output']) || !is_array($r['output'])) {
            throw new RuntimeException('Réponse de modèle illisible.');
        }
        $calls = $parts = [];
        $completed = ($r['status'] ?? 'completed') === 'completed';
        foreach ($r['output'] as $item) {
            if ($item['type'] === 'function_call') {
                $calls[] = ['id'=>$item['call_id'],'name'=>$item['name'],'args'=>json_decode($item['arguments'],true,64,JSON_THROW_ON_ERROR)];
            }
            foreach ($item['content'] ?? [] as $part) {
                if (($part['type'] ?? '') === 'output_text') {
                    $parts[] = $part['text'];
                } elseif (($part['type'] ?? '') === 'refusal') {
                    $completed = false;
                }
            }
        }
        return ['text'=>implode("\n",$parts),'calls'=>$calls,'items'=>$r['output'],'counts'=>$counts,'completed'=>$completed];
    }

    public function result(string $callId, string $output): array
    {
        return ['type'=>'function_call_output','call_id'=>$callId,'output'=>$output];
    }
}
