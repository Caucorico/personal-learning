<?php
declare(strict_types=1);

use Atelier\Infrastructure\{ClaudeModel,ResponsesModel};

return static function (callable $check): void {
    $schema = ['name'=>'get_usage','description'=>'Budget','inputSchema'=>['type'=>'object','properties'=>(object)[]]];
    $config = ['name'=>'modele-fixture','output'=>256];
    $history = [['role'=>'user','content'=>'Budget ?']];
    foreach (['https://api.openai.com/v1','https://api.mistral.ai/v1'] as $base) {
        $post = static function ($url,$headers,$body) use ($base,$check) {
            $check($url===$base.'/responses' && $body['store']===false && $body['max_output_tokens']===256 && $body['tools'][0]['name']==='get_usage','requête Responses · '.parse_url($base,PHP_URL_HOST));
            return ['output'=>[['type'=>'function_call','call_id'=>'abc','name'=>'get_usage','arguments'=>'{}']],
                'usage'=>['input_tokens'=>15,'output_tokens'=>3]];
        };
        $model = new ResponsesModel($base,'test',$post);
        $r = $model->respond($config,'Master',$history,[$schema]);
        $check($r['calls'][0]['name']==='get_usage' && $r['counts']['input']===15 && $model->result('abc','{}')['call_id']==='abc','lecture et retour d’outil Responses');
    }
    $post = static function ($url,$headers,$body) use ($check) {
        $last=end($body['messages']);
        $check(count($last['content'])===2 && $last['role']==='user' && $body['tools'][0]['input_schema']['type']==='object','résultats d’outils Claude regroupés');
        return ['content'=>[['type'=>'text','text'=>'Reçu']],'usage'=>['input_tokens'=>15,'cache_read_input_tokens'=>8,'output_tokens'=>3]];
    };
    $model = new ClaudeModel('test',$post);
    $history[] = ['role'=>'assistant','content'=>[['type'=>'tool_use','id'=>'a','name'=>'get_usage','input'=>(object)[]],['type'=>'tool_use','id'=>'b','name'=>'get_usage','input'=>(object)[]]]];
    $history[] = $model->result('a','{}');
    $history[] = $model->result('b','{}');
    $r = $model->respond($config,'Master',$history,[$schema]);
    $check($r['text']==='Reçu' && $r['counts']===['input'=>23,'output'=>3],'comptage des tokens Claude avec le cache');
};
