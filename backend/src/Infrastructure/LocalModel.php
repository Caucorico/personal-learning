<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\Engine;
use Atelier\Port\Model;

final class LocalModel implements Model
{
    public function respond(array $config, string $system, array $history, array $tools, ?\Closure $trace = null): array
    {
        $trace?->__invoke('request',Engine::json(['model'=>$config['name'],'system'=>$system,'messages'=>$history,'tools'=>$tools]));
        $job = json_decode($history[0]['content'],true,512,JSON_THROW_ON_ERROR);
        $text = '';
        $calls = [];
        if ($job['trigger'] === 'user' && count($history) === 1) {
            $calls[] = ['id'=>'agenda','name'=>'get_schedule','args'=>[]];
        } elseif ($job['trigger'] === 'user') {
            $slots = json_decode(end($history)['output'], true, 64, JSON_THROW_ON_ERROR);
            $text = 'Mode local · '.count($slots).' créneau(x) dans ton agenda. Tu peux modifier tes projets et préparer tes séances dans l’atelier. Pour une conversation libre, sélectionne un modèle distant dans les réglages.';
        }
        $answer = ['text'=>$text,'calls'=>$calls,'items'=>[],'counts'=>['input'=>0,'output'=>0]];
        $trace?->__invoke('response',Engine::json($answer));
        return $answer;
    }

    public function result(string $callId, string $output): array
    {
        return ['id'=>$callId,'output'=>$output];
    }
}
