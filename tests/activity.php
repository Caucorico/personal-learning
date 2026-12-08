<?php
declare(strict_types=1);

use Atelier\Application\{Catalog,ConsoleView,Engine,Workspace};
use Atelier\Bootstrap;
use Atelier\Infrastructure\ResponsesModel;

return static function (Bootstrap $app, callable $check): void {
    $catalog = new Catalog('[{"provider":"openai","model":"fixture","context":1000,"max_output":100,"input_usd_per_million":"1","output_usd_per_million":"2"}]');
    $jobs = $app->store->change(static function (&$s) {
        $s['agents']['master']['model'] = 'openai/fixture';
        $s['settings']['cap'] = 1000000;
        return [Workspace::queue($s,'master','wake','Premier test de trace'), Workspace::queue($s,'master','wake','Second test de trace')];
    });
    $round = 0;
    $view = new ConsoleView($catalog,$app->tools);
    $model = new ResponsesModel('https://fixture.invalid','fixture-secret',static function ($url,$headers,$body) use (&$round,$view,$app,$check) {
        if ($round===0) {
            $s = $app->store->read();
            $event = $view->events($s,['kind'=>'ia'])['items'][0];
            $pending = $view->eventTrace($app->store,$event['id']);
            $check($pending['pending'] && $pending['request']===$body && $pending['response']===null,
                'prompt déjà consultable pendant que le fournisseur prépare sa réponse');
        }
        return match (++$round) {
            1 => [200,Engine::json(['id'=>'fixture-first','output'=>[
                ['type'=>'function_call','name'=>'get_schedule','arguments'=>'{}','call_id'=>'lecture-agenda'],
                ['type'=>'function_call','name'=>'get_lesson','arguments'=>'{}','call_id'=>'leçon-incomplète'],
            ],'usage'=>['input_tokens'=>32,'output_tokens'=>7]])],
            2 => [200,'{"id":"fixture-second","output":[{"type":"message","content":[{"type":"output_text","text":"Bilan de test."}]}],"metadata":{}}'],
            3 => [0,false],
        };
    });
    $engine = new Engine($app->store,$app->tools,$catalog,fn()=>$model);
    $engine->next();
    $engine->next();
    $s = $app->store->read();
    $events = $view->events($s,['job'=>$jobs[0]])['items'];
    $kinds = array_column($events,'kind');
    $ai = array_values(array_filter($events,static fn($e)=>$e['kind']==='ia'));
    $tools = array_values(array_filter($events,static fn($e)=>isset($e['details']['tool'])));
    $measured = $ai[1]['details'];
    $related = $view->events($s,['model_call'=>$measured['model_call']]);
    $check($related['total']===3 && count($ai)===2 && count($tools)===2 && $tools[0]['details']['model_call']===$measured['model_call']
        && $tools[1]['details']['model_call']===$measured['model_call'] && $measured['input_tokens']===32 && $measured['output_tokens']===7,
        'deux outils du même tour renvoient à un seul appel IA mesuré');
    $toolError = $tools[0];
    $first = $view->eventTrace($app->store,$ai[1]['id']);
    $second = $view->eventTrace($app->store,$ai[0]['id']);
    $prompt = json_decode($second['request'],true,512,JSON_THROW_ON_ERROR);
    $firstPrompt = json_decode($first['request'],true,512,JSON_THROW_ON_ERROR);
    $check($ai[0]['has_trace'] && $ai[0]['details']['trigger']==='wake' && count($firstPrompt['input'])===1
        && str_contains($firstPrompt['input'][0]['content'],'Premier test de trace') && count($prompt['input'])===5
        && $prompt['input'][3]['call_id']==='lecture-agenda' && $prompt['input'][4]['output']===$s['toolTraces'][$toolError['id']]['response']
        && str_contains($first['response'],'fixture-first') && str_contains($second['response'],'"metadata":{}') && !$second['pending'],
        'chaque tour conserve son prompt et sa réponse, y compris les résultats des deux outils au tour suivant');
    $payload = $s['toolTraces'][$toolError['id']];
    $check($toolError['kind']==='erreur' && $toolError['details']['call_id']==='leçon-incomplète'
        && $payload['arguments']==='{}' && json_decode($payload['response'],true)['error']===$toolError['details']['error'],
        'arguments et réponse d’erreur conservés pour une demande du modèle');
    $end = $events[array_search('fin',$kinds,true)]['details'];
    $check($end['model_calls']===2 && $end['unmeasured_calls']===1 && $end['job_input']===32 && $end['job_output']===7
        && $ai[0]['details']['input_tokens']===null && $ai[0]['details']['outcome']==='Terminé',
        'total par exécution sans double comptage avec un appel sans compteurs');
    $failedEvent = $view->events($s,['job'=>$jobs[1],'kind'=>'ia'])['items'][0];
    $failed = $failedEvent['details'];
    $failureTrace = $view->eventTrace($app->store,$failedEvent['id']);
    $check($failed['outcome']==='Échec' && $failed['output_tokens']===null && $failureTrace['error']===$failed['error']
        && $failureTrace['request']!==null && $failureTrace['response']===null && !$failureTrace['pending'],
        'panne de transport distinguée d’une réponse vide, prompt envoyé conservé');
    $older = $s;
    $older['events'] = [['at'=>date(DATE_ATOM),'kind'=>'fin','text'=>'Exécution terminée','agent'=>'master','mission'=>null,'details'=>['job'=>$jobs[0]]]];
    $previous = $view->events($older,[])['items'][0]['details'];
    $check($previous['job_input']===32 && $previous['job_output']===7 && $previous['unmeasured_calls']===1,
        'consommation des anciennes exécutions retrouvée à partir des appels enregistrés');
    $app->store->change(static function (&$s) { $s['agents']['master']['model'] = 'local'; });
};
