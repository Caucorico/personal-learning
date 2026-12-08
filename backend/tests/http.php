<?php
declare(strict_types=1);

/** Exercise the real HTTP entry point, session cookie, assets and worker in an isolated workspace. */
return static function (callable $check): void {
    $project = dirname(__DIR__);
    $dir = sys_get_temp_dir().'/atelier-http-'.bin2hex(random_bytes(6));
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket,false);
    fclose($socket);
    $env = array_merge(getenv(), ['APP_DATA'=>$dir,'MODEL_CATALOG'=>'[]','TELEGRAM_CHAT_ID'=>'','TELEGRAM_BOT_TOKEN'=>'','MCP_TOKEN'=>'http-test-only']);
    $streams = [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']];
    $process = proc_open([PHP_BINARY,'-S',$address,'-t','public','public/index.php'],$streams,$pipes,$project,$env);
    $http = static function (string $path, string $method='GET', array $headers=[], ?array $payload=null) use ($address): array {
        $context=stream_context_create(['http'=>[
            'method'=>$method,'timeout'=>3,'ignore_errors'=>true,
            'header'=>implode("\r\n",array_merge(['Content-Type: application/json'],$headers)),
            'content'=>$payload===null ? '' : json_encode($payload,JSON_THROW_ON_ERROR),
        ]]);
        $body=@file_get_contents('http://'.$address.$path,false,$context);
        return [$body,$http_response_header ?? []];
    };
    try {
        for ($i=0;$i<80;++$i) {
            [$html,$headers]=$http('/');
            if ($html!==false) { break; }
            usleep(30000);
        }
        $check(is_string($html) && str_contains($html,'Atelier personnel') && preg_match('/name="csrf" content="([^"]+)"/',$html,$match)===1,'page web française et session HTTP');
        $cookie='';
        foreach ($headers as $header) {
            if (preg_match('/^Set-Cookie: ([^;]+)/i',$header,$m)) { $cookie=$m[1]; }
        }
        $csrf=['Cookie: '.$cookie,'X-CSRF-Token: '.$match[1]];
        [$assets,$assetHeaders]=$http('/app.js');
        $check(str_contains($html,'id="atelier-root"') && str_contains($html,'src="/app.js"')
            && is_string($assets) && str_contains($assets,'atelier-root') && str_contains($assets,'react-dom')
            && str_contains(implode(' ',$assetHeaders),'application/javascript'),'application React servie par le routeur HTTP');
        [, $denied]=$http('/api/action','POST',[],['action'=>'wake']);
        $check(str_contains($denied[0],'403'),'action web protégée par CSRF');
        [, $origin]=$http('/api/state','GET',['Origin: https://example.invalid']);
        $check(str_contains($origin[0],'403'),'origine étrangère rejetée');
        $action=['action'=>'message','args'=>['room'=>'general','text'=>'Consulter mon agenda','request_id'=>'test-retry']];
        [$first]=$http('/api/action','POST',$csrf,$action);
        [$second]=$http('/api/action','POST',$csrf,$action);
        $check($first===$second && isset(json_decode($first,true)['result']),'réessai HTTP sans seconde mise en file');
        $worker=proc_open([PHP_BINARY,'bin/console','atelier:work','--once'],$streams,$p,$project,$env);
        $check(proc_close($worker)===0,'worker Symfony exécutable sans navigateur');
        [$json]=$http('/api/state');
        $state=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        $check(count($state['messages'])===2 && $state['messages'][1]['author']==='master' && $state['budget']['cost']===0,'conversation web complète avec modèle local');
        [$json] = $http('/api/events?kind=ia');
        $calls = json_decode($json,true,512,JSON_THROW_ON_ERROR)['items'];
        [$payload] = $http('/api/events/'.$calls[0]['id'].'/trace');
        $exchange = json_decode($payload,true,512,JSON_THROW_ON_ERROR);
        $prompt = json_decode($exchange['request'],true,512,JSON_THROW_ON_ERROR);
        $reply = json_decode($exchange['response'],true,512,JSON_THROW_ON_ERROR);
        $check(count($calls)===2 && $calls[0]['has_trace'] && !str_contains($json,'Consulter mon agenda')
            && $calls[0]['details']['job']===$calls[1]['details']['job'] && $calls[0]['details']['model_call']!==$calls[1]['details']['model_call']
            && count($prompt['messages'])===2 && $prompt['messages'][1]['id']==='agenda' && $reply['text']===$state['messages'][1]['text'],
            'le détail HTTP de chaque tour restitue son propre prompt et la réponse complète du simulateur');
        $wake=proc_open([PHP_BINARY,'bin/console','atelier:wake'],$streams,$p,$project,$env);
        $check(proc_close($wake)===0,'commande utilisée par le cron exécutable');
        $worker=proc_open([PHP_BINARY,'bin/console','atelier:work','--once'],$streams,$p,$project,$env);
        proc_close($worker);
        [$json]=$http('/api/state');
        $updated=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        $check(count($updated['messages'])===2 && in_array('réveil',array_column($updated['events'],'kind'),true),'réveil du cron visible dans l’activité, silencieux dans le salon');
        [$usage]=$http('/api/usage?period=all');
        $check(json_decode($usage,true)[0]['calls']===3,'historique des appels consultable par période');
        [$lesson]=$http('/api/program?lesson=L001');
        $check(json_decode($lesson,true)['source']['titre']==='Sécurité 5 V','accès HTTP au contenu du parcours');
        [$rpc]=$http('/mcp','POST',['Authorization: Bearer http-test-only'],['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/call','params'=>['name'=>'get_usage']]);
        $check(isset(json_decode($rpc,true)['result']['content'][0]['text']),'consultation du budget via HTTP MCP');
        (new \Atelier\Bootstrap($dir))->store->change(static function (&$s) {
            \Atelier\Application\Workspace::message($s,null,'user','Question privée Telegram');
            \Atelier\Application\Workspace::message($s,null,'master','Réponse privée Telegram');
        });
        [$monitor] = $http('/api/telegram');
        [$dashboard] = $http('/api/state');
        [, $write] = $http('/api/telegram','POST',[],['text'=>'exemple']);
        $rows = json_decode($monitor,true,512,JSON_THROW_ON_ERROR);
        $check(array_column($rows,'text') === ['Question privée Telegram','Réponse privée Telegram']
            && $rows[1]['delivery'] === ['queued'] && !str_contains($dashboard,'privée Telegram') && str_contains($write[0],'404'),
            'historique Telegram consultable uniquement sur la page dédiée en lecture seule');

        $store = (new \Atelier\Bootstrap($dir))->store;
        $store->change(static function (&$s) {
            $s['events'] = [['at'=>date(DATE_ATOM),'kind'=>'erreur','agent'=>'master','mission'=>null,'text'=>'Ancienne erreur réseau']];
            $s['toolTraces'] = [];
            for ($n=1; $n<=220; ++$n) {
                \Atelier\Application\Workspace::event($s,'outil','Opération '.$n);
            }
            \Atelier\Application\Workspace::event($s,'erreur','Échec de l’exécution','iris',details:['error'=>'Accès refusé','code'=>403]);
        });
        $journal = static function (array $filters=[]) use ($http): array {
            [$json]=$http('/api/events?'.http_build_query($filters));
            return json_decode($json,true,512,JSON_THROW_ON_ERROR);
        };
        $first = $journal();
        $last = $journal(['page'=>999]);
        $check($first['total']===222 && count($first['items'])===15 && $first['items'][0]['id']===222
            && $last['page']===15 && end($last['items'])['text']==='Ancienne erreur réseau',
            'pagination antéchronologique sur tout le journal, anciennes entrées comprises');
        $store->change(static fn(&$s)=>\Atelier\Application\Workspace::event($s,'réveil','Nouvel événement'));
        $second = $journal(['page'=>2,'until'=>$first['until']]);
        $check($second['total']===222 && $second['latest']===223 && $second['items'][0]['id']===end($first['items'])['id']-1,
            'les nouvelles entrées ne décalent pas la page suivante');
        $found = $journal(['kind'=>'erreur','agent'=>'iris','q'=>'REFUSÉ']);
        $none = $journal(['kind'=>'outil','agent'=>'iris','page'=>3]);
        $check($found['total']===1 && $found['items'][0]['details']['code']===403 && $journal(['q'=>'erreur réseau'])['total']===1
            && $none['items']===[] && $none['page']===1,'filtres combinés, recherche dans les erreurs et sélection vide');
        [, $invalid] = $http('/api/events?page=-1');
        [$preview] = $http('/api/state?events=preview');
        $check(str_contains($invalid[0],'400') && count(json_decode($preview,true)['events'])===4,
            'paramètres de pagination validés et aperçu léger pour l’accueil');
        $action = ['action'=>'project','args'=>['title'=>'Projet de test','goal'=>'Objectif visible dans le détail']];
        [$saved]=$http('/api/action','POST',$csrf,$action);
        $row = $journal(['kind'=>'outil','q'=>'Objectif visible dans le détail'])['items'][0];
        [$payload] = $http('/api/events/'.$row['id'].'/trace');
        $trace = json_decode($payload,true,512,JSON_THROW_ON_ERROR);
        $check($row['details']['source']==='Interface web' && $row['has_trace'] && !str_contains(json_encode($row),'Objectif visible')
            && $trace['arguments']===$action['args'] && $trace['response']===json_decode($saved,true)['result'],
            'arguments et réponse web consultables à la demande et recherchables dans le journal');
        $rpc = ['jsonrpc'=>'2.0','id'=>27,'method'=>'tools/call','params'=>['name'=>'get_schedule']];
        [$response]=$http('/mcp','POST',['Authorization: Bearer http-test-only'],$rpc);
        $row = $journal(['kind'=>'mcp'])['items'][0];
        [$payload] = $http('/api/events/'.$row['id'].'/trace');
        $trace = json_decode($payload,false,512,JSON_THROW_ON_ERROR);
        $check($trace->arguments instanceof stdClass && $trace->response===json_decode(json_decode($response,true)['result']['content'][0]['text'])
            && $row['details']['call_id']===27 && $row['details']['description']!=='' && !isset($row['details']['model_call'])
            && !str_contains($payload,'http-test-only'),'trace MCP fidèle, y compris les arguments vides, sans en-tête d’authentification');
        $rpc['params'] = ['name'=>'save_project','arguments'=>['title'=>'Incomplet']];
        [$failure]=$http('/mcp','POST',['Authorization: Bearer http-test-only'],$rpc);
        $row = $journal(['kind'=>'erreur','q'=>'save_project'])['items'][0];
        [$payload] = $http('/api/events/'.$row['id'].'/trace');
        $trace = json_decode($payload,true,512,JSON_THROW_ON_ERROR);
        $check(json_decode($failure,true)['result']['isError'] && $trace['arguments']===$rpc['params']['arguments']
            && $trace['response']['error']===$row['details']['error'],'les erreurs d’outil MCP conservent les arguments reçus et la cause');
        [, $missing] = $http('/api/events/1/trace');
        $check(str_contains($missing[0],'404'),'aucune réponse d’outil inventée pour un ancien événement');
        $store->change(static fn(&$s)=>\Atelier\Application\Workspace::event($s,'ia','Ancien appel',details:['model_call'=>'ancien']));
        $old = $journal(['kind'=>'ia'])['items'][0];
        [, $missing] = $http('/api/events/'.$old['id'].'/trace');
        $check(!$old['has_trace'] && str_contains($missing[0],'404'),'ancien appel IA identifié sans reconstituer de prompt');
    } finally {
        proc_terminate($process);
        proc_close($process);
        foreach (glob($dir.'/model-traces/*') ?: [] as $file) { unlink($file); }
        if (is_dir($dir.'/model-traces')) { rmdir($dir.'/model-traces'); }
        foreach (glob($dir.'/*') ?: [] as $file) { unlink($file); }
        if (is_dir($dir)) { rmdir($dir); }
    }
};
