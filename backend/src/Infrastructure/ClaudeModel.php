<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Port\Model;
use RuntimeException;

final class ClaudeModel implements Model
{
    public function __construct(private string $key, private ?\Closure $post = null) {}

    public function respond(array $config, string $system, array $history, array $tools, ?\Closure $trace = null): array
    {
        $functions = [];
        foreach ($tools as $t) {
            $functions[] = ['name'=>$t['name'],'description'=>$t['description'],'input_schema'=>$t['inputSchema']];
        }
        // Claude expects parallel results grouped in the immediately following user message.
        $messages = [];
        foreach ($history as $item) {
            $last = array_key_last($messages);
            if ($last !== null && $item['role'] === 'user' && $messages[$last]['role'] === 'user'
                && is_array($item['content']) && is_array($messages[$last]['content'])) {
                array_push($messages[$last]['content'], ...$item['content']);
            } else {
                $messages[] = $item;
            }
        }
        $r = Http::json('https://api.anthropic.com/v1/messages', ['x-api-key: '.$this->key,'anthropic-version: 2023-06-01'], [
            'model'=>$config['name'],'system'=>$system,'messages'=>$messages,'tools'=>$functions,'max_tokens'=>$config['output'],
        ],$trace,$this->post);
        $u = $r['usage'] ?? [];
        $counts = isset($u['input_tokens'],$u['output_tokens']) ? [
            'input'=>$u['input_tokens']+($u['cache_creation_input_tokens'] ?? 0)+($u['cache_read_input_tokens'] ?? 0),
            'output'=>$u['output_tokens'],
        ] : null;
        if (($r['stop_reason'] ?? null) === 'max_tokens') {
            return ['text'=>'','calls'=>[],'items'=>[],'counts'=>$counts,'completed'=>false,'output_limit_reached'=>true];
        }
        if (!isset($r['content'])) {
            throw new RuntimeException('Réponse Claude illisible.');
        }
        $calls = $parts = [];
        foreach ($r['content'] as $block) {
            if ($block['type'] === 'tool_use') {
                $calls[] = ['id'=>$block['id'],'name'=>$block['name'],'args'=>$block['input']];
            } elseif ($block['type'] === 'text') {
                $parts[] = $block['text'];
            }
        }
        $completed = in_array($r['stop_reason'] ?? 'end_turn',['end_turn','stop_sequence','tool_use'],true);
        return ['text'=>implode("\n",$parts),'calls'=>$calls,'items'=>[['role'=>'assistant','content'=>$r['content']]],'counts'=>$counts,'completed'=>$completed];
    }

    public function result(string $callId, string $output): array
    {
        return ['role'=>'user','content'=>[['type'=>'tool_result','tool_use_id'=>$callId,'content'=>$output]]];
    }
}
