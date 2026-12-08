<?php
declare(strict_types=1);

use Atelier\Application\{Agenda,Budget,Catalog,ConsoleView,Engine,Workspace};
use Atelier\Bootstrap;
use Atelier\Infrastructure\Mcp;
use Atelier\Port\Model;
use Symfony\Component\HttpFoundation\Request;

require_once dirname(__DIR__).'/vendor/autoload.php';

(function (): void {
    $dir = sys_get_temp_dir().'/atelier-test-'.bin2hex(random_bytes(6));
    $app = new Bootstrap($dir);
    $i = 0;
    $check = static function (bool $ok, string $label) use (&$i): void {
        if (!$ok) { throw new RuntimeException('Échec · '.$label); }
        echo '  ✓ '.$label.PHP_EOL;
        ++$i;
    };
    $error = static function (callable $call): bool {
        try { $call(); } catch (DomainException) { return true; }
        return false;
    };
    $tool = static fn($name,$args=[],$actor='master')=>$app->store->change(fn(&$s)=>$app->tools->run($s,$actor,$name,$args));
    try {
        $modules = $app->program->modules();
        $check(count($modules) === 53 && array_sum(array_map(static fn($m)=>count($m['lessons']),$modules)) === 365,'365 leçons et 53 modules accessibles');
        $check($tool('get_lesson',['project'=>'electronique','lesson'=>'L365'])['source']['jour'] === 365,'consignes originales disponibles');
        $project = $tool('save_project',['title'=>'Moteur','goal'=>'Déplacer un personnage'])['project'];
        $assistant = $tool('create_agent',['name'=>'Ada','role'=>'Assister sur le moteur'])['agent_id'];
        $mission = $tool('delegate_task',['agent_id'=>$assistant,'prompt'=>'Tester un vecteur','project'=>$project]);
        $tool('message_agent',['mission_id'=>$mission['mission_id'],'text'=>'question-privee-unique'],$assistant);
        $tool('post_to_room',['room_id'=>$mission['room_id'],'text'=>'Question visible'],$assistant);
        $tool('submit_result',['mission_id'=>$mission['mission_id'],'summary'=>'Résultat interne'],$assistant);
        $s = $app->store->read();
        $screen = (new ConsoleView($app->catalog,$app->tools))->snapshot($s);
        $check(count($s['messages'])===1 && !str_contains(json_encode($screen),'question-privee-unique'),'échanges internes absents des salons et du tableau de bord');
        $check($s['missions'][$mission['mission_id']]['status']==='done','bilan remis au Master');
        $check($error(fn()=>$tool('post_to_room',['room_id'=>'general','text'=>'x'],$assistant)),'salons des assistants isolés');
        $app->store->change(static function (&$s) {
            $s['jobs']=[];
            Workspace::wake($s,1800);
            Workspace::wake($s,1801);
        });
        $check(count($app->store->read()['jobs'])===1,'un réveil par tranche de cinq minutes');
        $app->engine->next();
        $s=$app->store->read();
        $check(count($s['usage'])===1 && count($s['messages'])===1,'réveil silencieux en un appel · '.end($s['events'])['text']);
        $app->store->change(static fn(&$s)=>Workspace::message($s,'general','user','Agenda ?'));
        $app->engine->next();
        $s=$app->store->read();
        $check(count($s['usage'])===3 && count($s['messages'])===3,'réponse avec aller-retour outil');
        $check(count((new Bootstrap($dir))->store->read()['messages'])===3,'persistance après réouverture');
        $id = $tool('set_slot',['title'=>'Atelier','start'=>'2026-12-01T17:15','repeat'=>'daily'])['slot'];
        $tool('postpone_slot',['id'=>$id,'original'=>'2026-12-04T17:15','start'=>'2026-12-04T18:00']);
        $upcoming=Agenda::upcoming($app->store->read()['agenda'],new DateTimeImmutable('2026-12-04'));
        $check($upcoming[0]['start']==='2026-12-04T18:00' && $upcoming[1]['start']==='2026-12-05T17:15','report sans modifier la récurrence');
        $catalog = new Catalog('[{"provider":"openai","model":"test","context":1000,"max_output":100,"input_usd_per_million":"10","output_usd_per_million":"20"}]');
        $cfg=$catalog->models['openai/test'];
        $view=new ConsoleView($catalog,$app->tools);
        $app->store->change(fn(&$s)=>$view->act($s,'settings',['cap'=>'0.02','period'=>'day','default'=>'openai/test']));
        $newAgent=$tool('create_agent',['name'=>'Noé','role'=>'Tester le budget'])['agent_id'];
        $s=$app->store->read();
        $check($s['agents'][$newAgent]['model']==='openai/test' && $s['agents'][$assistant]['model']==='local','défaut copié à la création');
        $hold=$app->store->change(fn(&$s)=>Budget::reserve($s,$newAgent,'openai/test',$cfg,'t1'));
        $check($error(fn()=>$app->store->change(fn(&$s)=>Budget::reserve($s,'master','openai/test',$cfg,'t2'))),'réservation commune aux agents');
        $app->store->change(fn(&$s)=>Budget::settle($s,$hold,$cfg,null));
        $check(Budget::summary($app->store->read(),$newAgent)['held']===12000,'réserve conservée si usage inconnu');
        $app->store->change(fn(&$s)=>Budget::settle($s,$hold,$cfg,['input'=>10,'output'=>5]));
        $balance=Budget::summary($app->store->read(),$newAgent);
        $check($balance['personal']===200 && $balance['available']===19800,'comptabilisation en microdollars');
        $app->store->change(function (&$s) use ($newAgent,$view) {
            $view->act($s,'settings',['cap'=>'0','period'=>'day','default'=>'local']);
            Workspace::queue($s,$newAgent,'wake','test');
        });
        $fake = new class implements Model {
            public int $calls=0;
            public function respond(array $config,string $system,array $history,array $tools,?\Closure $trace = null): array { ++$this->calls; throw new RuntimeException('Aucun appel attendu.'); }
            public function result(string $callId,string $output): array { return []; }
        };
        (new Engine($app->store,$app->tools,$catalog,fn()=>$fake))->next();
        $events=$app->store->read()['events'];
        $check($fake->calls===0 && end($events)['kind']==='erreur','plafond zéro appliqué avant le fournisseur');
        $check(end($events)['details']['error']==='Budget insuffisant pour couvrir cet appel.' && isset(end($events)['details']['job']),
            'le journal conserve le motif de l’échec et la référence de l’exécution');
        $key=$app->store->change(fn(&$s)=>$view->act($s,'token',['agent'=>$assistant]));
        $rpc=static function ($method,$params=[]) use ($app,$key) {
            $q=Request::create('/mcp','POST',[],[],[],['HTTP_AUTHORIZATION'=>'Bearer '.$key],json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params]));
            return json_decode(Mcp::handle($app,$q)->getContent(),true);
        };
        $check(isset($rpc('initialize',['protocolVersion'=>'2025-11-25'])['result']['capabilities']['tools']),'initialisation MCP');
        $names=array_column($rpc('tools/list')['result']['tools'],'name');
        $check(in_array('get_usage',$names,true) && !in_array('create_agent',$names,true),'catalogue MCP selon le rôle');
        $check(isset($rpc('tools/call',['name'=>'get_usage','arguments'=>(object)[]])['result']['content'][0]['text']),'appel MCP authentifié');
        $check(Mcp::handle($app,Request::create('/mcp','POST'))->getStatusCode()===401,'MCP privé par défaut');
        $tool('record_session',['project'=>'electronique','lesson'=>'L001','summary'=>'Confusion sur les unités','status'=>'a_revoir']);
        $tool('record_session',['project'=>'electronique','lesson'=>'L001','summary'=>'Exercice réussi','status'=>'acquis']);
        $progress=$tool('get_progress',['project'=>'electronique']);
        $check($progress['sessions']===2 && $progress['lessons']['L001']==='acquis','progression calculée sur les tentatives conservées');
        $app->store->change(static function (&$s) { $s['settings']['cap']=20000; });
        $unknown=$app->store->change(fn(&$s)=>Budget::reserve($s,$newAgent,'openai/test',$cfg,'t3'));
        $check($error(fn()=>$app->store->change(fn(&$s)=>Budget::reconcile($s,$unknown,900))),'appel en cours protégé du rapprochement manuel');
        $app->store->change(fn(&$s)=>Budget::settle($s,$unknown,$cfg,null));
        $app->store->change(fn(&$s)=>Budget::reconcile($s,$unknown,900));
        $check(Budget::summary($app->store->read(),$newAgent)['held']===0 && Budget::summary($app->store->read(),$newAgent)['personal']===1100,'rapprochement d’une dépense incertaine sans double comptage');
        $proposal = ['room_id'=>'general','text'=>'Prêt pour la séance ?','slot_id'=>$id,'occurrence'=>'2026-12-04T18:00'];
        $posted = $tool('post_to_room',$proposal);
        $check($tool('post_to_room',$proposal)['message'] === $posted['message'],'proposition de créneau idempotente');
        (require __DIR__.'/agents.php')($app,$check);
        (require __DIR__.'/activity.php')($app,$check);
        (require __DIR__.'/adapters.php')($check);
        (require __DIR__.'/parallel.php')($check);
        (require __DIR__.'/http.php')($check);
        (require __DIR__.'/telegram.php')($app,$check);
        echo "$i vérifications réussies.".PHP_EOL;
    } finally {
        foreach (glob($dir.'/model-traces/*') ?: [] as $file) { unlink($file); }
        if (is_dir($dir.'/model-traces')) { rmdir($dir.'/model-traces'); }
        foreach (glob($dir.'/*') ?: [] as $file) { unlink($file); }
        if (is_dir($dir)) { rmdir($dir); }
    }
})();
