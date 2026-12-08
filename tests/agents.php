<?php
declare(strict_types=1);

use Atelier\Application\{Engine,Workspace};
use Atelier\Bootstrap;
use Atelier\Port\Model;

return static function (Bootstrap $app, callable $check): void {
    $project = $app->store->change(fn(&$s)=>$app->tools->run($s,'master','save_project',['title'=>'Biologie','goal'=>'Choisir un parcours']))['project'];
    $fake = new class($project) implements Model {
        public array $seen = [];
        public string $assistant = '';
        public function __construct(private string $project) {}
        public function respond(array $config,string $system,array $history,array $tools,?\Closure $trace = null): array
        {
            $c = json_decode($history[0]['content'],true);
            $trigger = $c['trigger'];
            $this->seen[] = $c;
            $round = count($history);
            $call = null;
            if ($trigger === 'wake' && $round === 1) {
                $call = ['create_agent',['name'=>'Iris','role'=>'Préparer la biologie']];
            } elseif ($trigger === 'wake' && $round === 2) {
                $this->assistant = json_decode($history[1]['output'],true)['agent_id'];
                $call = ['delegate_task',['agent_id'=>$this->assistant,'project'=>$this->project,'prompt'=>'Prépare une première activité.']];
            } elseif ($trigger === 'mission' && $round === 1) {
                $call = ['save_work',['mission_id'=>$c['mission_id'],'title'=>'Observer une feuille','content'=>'Document détaillé réservé au fil de travail.']];
            } elseif ($trigger === 'mission' && $round === 2) {
                $ref = json_decode($history[1]['output'],true)['reference'];
                $call = ['submit_result',['mission_id'=>$c['mission_id'],'summary'=>'Activité prête.','references'=>$ref]];
            } elseif ($trigger === 'submit_result' && $round === 1) {
                $call = ['post_to_room',['room_id'=>'general','text'=>'Iris a préparé ton activité de biologie.']];
            }
            $calls = $call ? [['name'=>$call[0],'args'=>$call[1],'id'=>'call-'.$round]] : [];
            return ['text'=>'','counts'=>['input'=>0,'output'=>0],'items'=>[],'calls'=>$calls];
        }
        public function result(string $callId,string $output): array
        {
            return ['id'=>$callId,'output'=>$output];
        }
    };
    $before = count($app->store->read()['messages']);
    $app->store->change(static fn(&$s)=>Workspace::queue($s,'master','wake','Réveil de test'));
    $engine = new Engine($app->store,$app->tools,$app->catalog,fn()=>$fake);
    for ($i=0; $i<5 && $engine->next(); ++$i) {}
    $s = $app->store->read();
    $messages = array_slice(array_values($s['messages']),$before);
    $last = end($fake->seen);
    $check(count($messages)===1 && $messages[0]['text']==='Iris a préparé ton activité de biologie.','délégation autonome, bilan interne et publication choisie par le Master');
    $check($last['agent_id']==='master' && !str_contains(json_encode($last,JSON_UNESCAPED_UNICODE),'Document détaillé'),'document complet hors du contexte du Master');
    $reference=array_key_last($s['works']);
    $doc=$app->tools->run($s,'master','read_work',['reference'=>$reference]);
    $check($doc['project']===$project && $doc['title']==='Observer une feuille','document consultable à la demande');
};
