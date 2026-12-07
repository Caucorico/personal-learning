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
        $check(str_contains($assets,'function atelier()') && str_contains(implode(' ',$assetHeaders),'application/javascript'),'JavaScript servi par le routeur HTTP');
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
        $check(str_contains($html,'href="#telegram"') && array_column($rows,'text') === ['Question privée Telegram','Réponse privée Telegram']
            && $rows[1]['delivery'] === ['queued'] && !str_contains($dashboard,'privée Telegram') && str_contains($write[0],'404'),
            'historique Telegram consultable uniquement sur la page dédiée en lecture seule');

        $store = (new \Atelier\Bootstrap($dir))->store;
        $store->change(static function (&$s) {
            $s['events'] = [['at'=>date(DATE_ATOM),'kind'=>'erreur','agent'=>'master','mission'=>null,'text'=>'Ancienne erreur réseau']];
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
    } finally {
        proc_terminate($process);
        proc_close($process);
        foreach (glob($dir.'/*') ?: [] as $file) { unlink($file); }
        if (is_dir($dir)) { rmdir($dir); }
    }
};
