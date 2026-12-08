<?php
declare(strict_types=1);

use Atelier\Application\{ConsoleView,Engine,Tools,Workspace};
use Atelier\Bootstrap;
use Atelier\Infrastructure\Telegram;
use Atelier\Port\Model;

return static function (Bootstrap $app, callable $check): void {
    $incoming = [];
    $sends = [];
    $sendResult = ['ok'=>true,'result'=>['message_id'=>12]];
    $pollFails = false;
    $api = static function ($url,$headers,$body) use (&$incoming,&$sends,&$sendResult,&$pollFails) {
        if (str_ends_with($url,'/getUpdates')) {
            if ($pollFails) { throw new RuntimeException('Conflit de polling simulé.',409); }
            return ['ok'=>true,'result'=>$incoming];
        }
        $sends[] = $body;
        return $sendResult;
    };
    $update = static fn($id,$chat,$text,$type='private')=>[
        'update_id'=>$id,'message'=>['chat'=>['id'=>$chat,'type'=>$type],'text'=>$text],
    ];
    $before = $app->store->read();
    $setup = new Telegram($app->store,'fixture','nom_utilisateur',$api);
    $disabled = new Tools($app->program,$setup->hasPrivateChat());
    $check(!isset($disabled->definitions('master')['send_message']),'un nom Telegram ne suffit pas pour activer les envois');
    $incoming = [$update(1,111,'/id'),$update(2,111,'Bonjour'),$update(3,-100,'/id','group')];
    $setup->tick();
    $setup->tick();
    $state = $app->store->read();
    $check(count($sends)===1 && $sends[0]['chat_id']==='111' && str_contains($sends[0]['text'],'111') && $state['jobs']===$before['jobs'],
        '/id répond une fois dans le chat privé sans déclencher le Master');
    $telegram = new Telegram($app->store,'fixture','111',$api);
    $tools = new Tools($app->program,$telegram->hasPrivateChat());
    $publish = static fn($text)=>$app->store->change(fn(&$s)=>$tools->run($s,'master','send_message',['text'=>$text]));
    $out = $publish('Texte réservé à Telegram');
    $state = $app->store->read();
    $screen = (new ConsoleView($app->catalog,$tools))->snapshot($state);
    $check($out['status']==='queued' && isset($state['messages'][$out['message']]) && !in_array('Texte réservé à Telegram',array_column($screen['messages'],'text'),true),
        'send_message en file et en mémoire du Master, sans copie dans le salon');
    $pollFails = true;
    try { $telegram->tick(); } catch (RuntimeException $e) { if ($e->getCode()!==409) { throw $e; } }
    $state = $app->store->read();
    $check($state['outbox'][$out['message'].'-0']['status']==='sent' && end($sends)===['chat_id'=>'111','text'=>'Texte réservé à Telegram'],
        'envoi accepté même si la lecture des réponses Telegram échoue');
    $pollFails = false;
    $incoming = [$update(4,222,'/id'),$update(5,222,'Autre conversation'),$update(6,-2,'Message de groupe','group'),$update(7,111,'Ma réponse')];
    $telegram->tick();
    $state = $app->store->read();
    $job = end($state['jobs']);
    $check(count($sends)===2 && count($state['jobs'])===count($before['jobs'])+1 && $job['origin']==='telegram' && $job['text']==='Ma réponse',
        'seule la conversation configurée peut solliciter le Master');
    $refused = $publish('Envoi refusé');
    $sendResult = ['ok'=>false,'error_code'=>403];
    $telegram->tick();
    $state = $app->store->read();
    $check($state['outbox'][$refused['message'].'-0']['status']==='failed' && str_contains(end($state['events'])['text'],'403'),
        'le refus du bot apparaît dans Activité');
    $unknown = $publish('Envoi incertain');
    $sendResult = ['ok'=>true,'result'=>[]];
    $telegram->tick();
    $telegram->tick();
    $check($app->store->read()['outbox'][$unknown['message'].'-0']['status']==='unknown' && count($sends)===4,
        'une livraison incertaine ne provoque aucun doublon');
    $deferred = $publish('Envoi différé');
    $sendResult = ['ok'=>false,'error_code'=>429];
    $telegram->tick();
    $telegram->tick();
    $entry = $app->store->read()['outbox'][$deferred['message'].'-0'];
    $check($entry['status']==='queued' && $entry['retry_at']>time() && count($sends)===5,'attente avant de retenter un envoi limité par Telegram');

    $app->store->change(static fn(&$s)=>Workspace::message($s,'general','user','Question du salon'));
    $model = new class implements Model {
        public array $contexts = [];
        public array $tools = [];
        public function respond(array $config,string $system,array $history,array $tools,?\Closure $trace = null): array
        {
            $context = json_decode($history[0]['content'],true);
            $channel = $context['channel'];
            $this->contexts[$channel] = $context;
            $this->tools[$channel] = array_column($tools,'name');
            $call = $channel === 'telegram'
                ? ['name'=>'post_to_room','args'=>['room_id'=>'general','text'=>'Publication croisée interdite']]
                : ['name'=>'send_message','args'=>['text'=>'Envoi Telegram demandé sur le web']];
            return ['text'=>'Réponse directe '.$channel,'counts'=>['input'=>0,'output'=>0],'items'=>[],
                'calls'=>count($history) === 1 ? [['id'=>'test']+$call] : []];
        }
        public function result(string $callId,string $output): array { return ['id'=>$callId,'output'=>$output]; }
    };
    $engine = new Engine($app->store,$tools,$app->catalog,fn()=>$model);
    $engine->next();
    $engine->next();
    $state = $app->store->read();
    $view = new ConsoleView($app->catalog,$tools);
    $web = array_column($view->snapshot($state)['messages'],'text');
    $chat = array_column($view->telegramMessages($state),'text');
    $check(in_array('Réponse directe web',$web,true) && !in_array('Ma réponse',$web,true) && !in_array('Réponse directe telegram',$web,true)
        && !in_array('Publication croisée interdite',$web,true) && in_array('Réponse directe telegram',$chat,true) && !in_array('Question du salon',$chat,true),
        'chaque réponse directe revient à son canal même après un appel d’outil');
    $check($model->contexts['telegram']['room_id'] === null && !in_array('post_to_room',$model->tools['telegram'],true)
        && !in_array('Question du salon',array_column($model->contexts['telegram']['recent_messages'],'text'),true)
        && !in_array('Ma réponse',array_column($model->contexts['web']['recent_messages'],'text'),true),
        'le modèle reçoit uniquement l’historique de la conversation active');

    $legacy = Workspace::initial();
    $old = ['room'=>'general','author'=>'user','text'=>'Même texte','at'=>date(DATE_ATOM)];
    $legacy['messages'] = ['web'=>$old,'incoming'=>$old,'outgoing'=>array_replace($old,['author'=>'master'])];
    foreach (['web','telegram'] as $origin) {
        $id = Workspace::queue($legacy,'master','user','Même texte','general');
        $legacy['jobs'][$id]['origin'] = $origin;
    }
    $legacy['outbox']['outgoing-0'] = ['text'=>'Même texte','status'=>'sent','room'=>'general'];
    Workspace::restoreMessageChannels($legacy);
    $once = $legacy;
    Workspace::restoreMessageChannels($legacy);
    $check($once === $legacy && array_column($legacy['messages'],'channel') === ['web','telegram','telegram']
        && $legacy['jobs'][$id]['room'] === null && $legacy['jobs'][$id]['message_id'] === 'incoming'
        && $legacy['outbox']['outgoing-0']['status'] === 'sent',
        'anciens échanges reclassés sans confondre deux textes identiques ni remettre un message en file');
};
