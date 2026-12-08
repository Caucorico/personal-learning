<?php
declare(strict_types=1);

use Atelier\Infrastructure\{ClaudeModel,ResponsesModel};

return static function (callable $check): void {
    $schema = ['name'=>'get_usage','description'=>'Budget','inputSchema'=>['type'=>'object','properties'=>(object)[]]];
    $config = ['name'=>'modele-fixture','output'=>256];
    $history = [['role'=>'user','content'=>'Budget ?']];
    $bodies = [];
    $trace = static function (string $part,string $body) use (&$bodies) { $bodies[$part] = $body; };
    foreach (['https://api.openai.com/v1','https://api.mistral.ai/v1'] as $base) {
        $post = static function ($url,$headers,$raw) use ($base,$check,&$bodies) {
            $body = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            $check($url===$base.'/responses' && $body['store']===false && $body['max_output_tokens']===256 && $body['tools'][0]['name']==='get_usage','requête Responses · '.parse_url($base,PHP_URL_HOST));
            $check($bodies['request']===$raw && $body['instructions']==='Master' && $body['input'][0]['content']==='Budget ?',
                'le prompt et les outils sont enregistrés avant l’envoi HTTP');
            return [200,'{"id":"rep-1","metadata":{},"output":[{"type":"function_call","call_id":"abc","name":"get_usage","arguments":"{}"}],"usage":{"input_tokens":15,"output_tokens":3}}'];
        };
        $model = new ResponsesModel($base,'test',$post);
        $r = $model->respond($config,'Master',$history,[$schema],$trace);
        $check($r['calls'][0]['name']==='get_usage' && $r['counts']['input']===15 && $model->result('abc','{}')['call_id']==='abc'
            && str_contains($bodies['response'],'"id":"rep-1","metadata":{}'),'lecture et retour d’outil Responses, réponse originale préservée');
    }
    $post = static function ($url,$headers,$raw) use ($check,&$bodies) {
        $body = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $last=end($body['messages']);
        $check($bodies['request']===$raw && count($last['content'])===2 && $last['role']==='user' && $body['tools'][0]['input_schema']['type']==='object','résultats d’outils Claude regroupés dans la requête enregistrée');
        return [200,'{"id":"claude-1","stop_reason":"end_turn","content":[{"type":"text","text":"Reçu"}],"usage":{"input_tokens":15,"cache_read_input_tokens":8,"output_tokens":3}}'];
    };
    $model = new ClaudeModel('test',$post);
    $history[] = ['role'=>'assistant','content'=>[['type'=>'tool_use','id'=>'a','name'=>'get_usage','input'=>(object)[]],['type'=>'tool_use','id'=>'b','name'=>'get_usage','input'=>(object)[]]]];
    $history[] = $model->result('a','{}');
    $history[] = $model->result('b','{}');
    $r = $model->respond($config,'Master',$history,[$schema],$trace);
    $check($r['text']==='Reçu' && $r['counts']===['input'=>23,'output'=>3] && json_decode($bodies['response'],true)['stop_reason']==='end_turn',
        'réponse Claude complète et comptage des tokens avec le cache');
    $denied = new ClaudeModel('fixture-private-key',static fn()=>[401,'{"error":"invalid key fixture-private-key"}']);
    try { $denied->respond($config,'Master',$history,[$schema],$trace); } catch (RuntimeException $error) {}
    $check(($error ?? null)?->getCode()===401 && str_contains($bodies['response'],'invalid key') && !str_contains(implode('',$bodies),'fixture-private-key'),
        'corps de l’erreur HTTP consultable, clé d’authentification masquée');
    foreach (['<html>Indisponible</html>',''] as $raw) {
        $invalid = new ResponsesModel('https://fixture.invalid','test',static fn()=>[200,$raw]);
        $parseError = null;
        try { $invalid->respond($config,'Master',$history,[$schema],$trace); } catch (JsonException $parseError) {}
        $check($parseError!==null && $bodies['response']===$raw,'corps reçu conservé même si le JSON est illisible ou vide');
    }
};
