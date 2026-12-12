<?php
declare(strict_types=1);

use Atelier\Application\{Catalog, Engine, Workspace};
use Atelier\Port\Model;

it('charge l’historique du tuteur et mesure le contexte indépendamment pour chaque salon', function (int $window) {
    $catalog = new Catalog(json_encode([['provider'=>'openai','model'=>'room-fixture','context'=>$window,'max_output'=>100,
        'input_usd_per_million'=>'1','output_usd_per_million'=>'2']], JSON_THROW_ON_ERROR));
    [$agent,$room,$otherRoom,$olderMessages] = $this->app->store->change(static function (&$s) {
        $agent = Workspace::agent($s,'Léa','Accompagner les révisions');
        $s['agents'][$agent]['model'] = 'openai/room-fixture';
        $s['settings']['cap'] = Catalog::money('1');
        $room = Workspace::id();
        $otherRoom = Workspace::id();
        $s['rooms'][$room] = ['name'=>'Révisions','agent'=>$agent,'project'=>null];
        $s['rooms'][$otherRoom] = ['name'=>'Autre sujet','agent'=>$agent,'project'=>null];
        $messages = [];
        for ($i=1; $i<=24; ++$i) {
            $text = "Message $i ".str_repeat('Électronique "et mesures". ', 40);
            Workspace::message($s,$room,$agent,$text);
            $messages[] = trim($text);
        }
        Workspace::message($s,$otherRoom,$agent,'Texte de l’autre salon');
        Workspace::message($s,null,'master','Texte Telegram');
        Workspace::message($s,$room,'user','Reprenons les mesures.');
        return [$agent,$room,$otherRoom,$messages];
    });

    $model = new class implements Model {
        public array $requests = [];

        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            $data = json_decode($history[0]['content'],true,512,JSON_THROW_ON_ERROR);
            $input = (int) ceil(strlen($history[0]['content'])/4);
            $this->requests[] = ['data'=>$data,'input'=>$input];
            return ['text'=>'Reprenons.','calls'=>[],'items'=>[],'counts'=>['input'=>$input,'output'=>12]];
        }

        public function result(string $callId, string $output): array
        {
            return [];
        }
    };
    $engine = new Engine($this->app->store,$this->app->tools,$catalog,static fn() => $model);
    $preview = $engine->roomContext($this->app->store->read(),$room);
    expect($preview)->toMatchArray(['preview'=>true,'window'=>$window,'model'=>'openai/room-fixture']);
    expect($engine->next())->toBeTrue();

    $request = $model->requests[0];
    $messages = array_column($request['data']['recent_messages'],'text');
    $omitted = $request['data']['room_history_omitted'];
    expect($messages)->toBe(array_slice([...$olderMessages,'Reprenons les mesures.'],$omitted))
        ->not->toContain('Texte de l’autre salon','Texte Telegram');
    if ($window === 50000) {
        expect($omitted)->toBe(0);
    } else {
        expect($omitted)->toBeGreaterThan(0);
        $before = $request['data']['recent_messages'][0]['id'];
        $earlier = [];
        do {
            $page = $this->tool('get_room_history',['room_id'=>$room,'before'=>$before],$agent);
            array_unshift($earlier,...array_column($page['messages'],'text'));
            $before = $page['next_before'];
        } while ($before !== null);
        expect($earlier)->toBe(array_slice($olderMessages,0,$omitted));
    }

    $s = $this->app->store->read();
    $measured = $engine->roomContext($s,$room);
    expect($measured)->toMatchArray(['input_reported'=>$request['input'],
        'remaining_estimate'=>$window-$request['input']-100])
        ->and($measured['input_estimate']+$measured['output_reserved'])->toBeLessThanOrEqual($window)
        ->and($engine->roomContext($s,$otherRoom)['preview'])->toBeTrue();
    expect(fn() => $this->tool('get_room_history',['room_id'=>'general'],$agent))->toThrow(DomainException::class);

    $this->app->store->change(static fn(&$s) => Workspace::message($s,$otherRoom,'user','Autre question'));
    expect($engine->next())->toBeTrue();
    $s = $this->app->store->read();
    expect($engine->roomContext($s,$room))->toBe($measured)
        ->and($engine->roomContext($s,$otherRoom)['input_reported'])->toBe($model->requests[1]['input']);
    $s['agents'][$agent]['model'] = 'local';
    expect($engine->roomContext($s,$room))->toMatchArray(['preview'=>true,'model'=>'local']);
})->with(['fenêtre suffisante'=>50000,'fenêtre limitée'=>6000]);
