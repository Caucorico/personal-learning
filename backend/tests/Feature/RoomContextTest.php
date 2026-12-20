<?php
declare(strict_types=1);

use Atelier\Application\{Catalog, Engine, Workspace};
use Atelier\Port\Model;

it('charge les messages récents des salons attribués et mesure chaque conversation', function (int $window, bool $isMaster) {
    $catalog = new Catalog(json_encode([['provider'=>'openai','model'=>'room-fixture','context'=>$window,'max_output'=>100,
        'input_usd_per_million'=>'1','output_usd_per_million'=>'2']], JSON_THROW_ON_ERROR));
    [$agent,$room,$otherRoom,$unassignedRoom,$messages] = $this->app->store->change(static function (&$s) use ($isMaster) {
        $tutor = Workspace::agent($s,'Léa','Accompagner les révisions');
        $agent = $isMaster ? 'master' : $tutor;
        $s['agents'][$agent]['model'] = 'openai/room-fixture';
        $s['settings']['cap'] = Catalog::money('1');
        $room = Workspace::id();
        $otherRoom = Workspace::id();
        $unassignedRoom = Workspace::id();
        $deletedRoom = Workspace::id();
        $s['rooms'][$room] = ['name'=>'Révisions','agent'=>$agent,'project'=>null];
        $s['rooms'][$otherRoom] = ['name'=>'Autre sujet','agent'=>$agent,'project'=>null];
        $s['rooms'][$unassignedRoom] = ['name'=>'Salon séparé','agent'=>$isMaster ? $tutor : 'master','project'=>null];
        $s['rooms'][$deletedRoom] = ['name'=>'Salon supprimé','agent'=>$agent,'project'=>null];
        $messages = [];
        for ($i=1; $i<=24; ++$i) {
            $text = "Message $i ".str_repeat('Électronique "et mesures". ', 40);
            $source = $i % 2 === 0 ? $otherRoom : $room;
            $messages[] = ['id'=>Workspace::message($s,$source,$agent,$text),'room'=>$source];
        }
        Workspace::message($s,$unassignedRoom,$s['rooms'][$unassignedRoom]['agent'],'Texte du salon séparé');
        Workspace::message($s,$deletedRoom,$agent,'Texte du salon supprimé');
        Workspace::delete($s,'rooms',$deletedRoom);
        Workspace::message($s,null,'master','Texte Telegram');
        $messages[] = ['id'=>Workspace::message($s,$otherRoom,$agent,'Texte de l’autre salon'),'room'=>$otherRoom];
        $messages[] = ['id'=>Workspace::message($s,$room,'user','Reprenons les mesures.'),'room'=>$room];
        return [$agent,$room,$otherRoom,$unassignedRoom,$messages];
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
    expect($preview)->toMatchArray(['preview'=>true,'window'=>$window,'model'=>'openai/room-fixture'])
        ->and($preview['input_estimate']+$preview['output_reserved'])->toBeLessThanOrEqual($window);
    expect($engine->next())->toBeTrue();

    $request = $model->requests[0];
    $recent = array_map(static fn(array $m) => ['id'=>$m['id'],'room'=>$m['room']],$request['data']['recent_messages']);
    $omitted = $request['data']['room_history_omitted'];
    expect($request['data']['room_id'])->toBe($room);
    expect($recent)->toBe(array_slice($messages,$omitted));
    expect(array_column($recent,'room'))->toContain($room,$otherRoom);
    if ($window === 50000) {
        expect($omitted)->toBe(0);
    } else {
        expect($omitted)->toBeGreaterThan(0);
        $older = array_slice($messages,0,$omitted);
        foreach ([$room,$otherRoom] as $source) {
            $sameRoom = static fn(array $m): bool => $m['room'] === $source;
            $before = array_column(array_filter($recent,$sameRoom),'id')[0] ?? null;
            $earlier = [];
            do {
                $arguments = $before === null ? ['room_id'=>$source] : ['room_id'=>$source,'before'=>$before];
                $page = $this->tool('get_room_history',$arguments,$agent);
                array_unshift($earlier,...array_column($page['messages'],'id'));
                $before = $page['next_before'];
            } while ($before !== null);
            expect($earlier)->toBe(array_column(array_filter($older,$sameRoom),'id'));
        }
    }

    $s = $this->app->store->read();
    $measured = $engine->roomContext($s,$room);
    expect($measured)->toMatchArray(['input_reported'=>$request['input'],
        'remaining_estimate'=>$window-$request['input']-100])
        ->and($measured['input_estimate']+$measured['output_reserved'])->toBeLessThanOrEqual($window)
        ->and($engine->roomContext($s,$otherRoom)['preview'])->toBeTrue();
    expect(fn() => $this->tool('get_room_history',['room_id'=>$unassignedRoom],$agent))->toThrow(DomainException::class);

    $this->app->store->change(static fn(&$s) => Workspace::message($s,$otherRoom,'user','Autre question'));
    expect($engine->next())->toBeTrue();
    $s = $this->app->store->read();
    expect($engine->roomContext($s,$room))->toBe($measured)
        ->and($engine->roomContext($s,$otherRoom)['input_reported'])->toBe($model->requests[1]['input']);
    $s['agents'][$agent]['model'] = 'local';
    expect($engine->roomContext($s,$room))->toMatchArray(['preview'=>true,'model'=>'local']);

    if ($isMaster) {
        $this->app->store->change(static fn(&$s) => Workspace::wake($s,time()));
        expect($engine->next())->toBeTrue();
        $wake = $model->requests[2]['data'];
        $wakeMessages = array_column($wake['recent_messages'],'text');
        expect($wake['room_id'])->toBeNull();
        expect($wakeMessages)->toContain('Reprenons les mesures.','Texte de l’autre salon')
            ->not->toContain('Texte du salon séparé','Texte du salon supprimé','Texte Telegram');
        if ($window === 50000) {
            $wakeIds = array_column($wake['recent_messages'],'id');
            expect(array_slice($wakeIds,0,count($messages)))->toBe(array_column($messages,'id'));
        }
    }
})->with([
    'tuteur, fenêtre suffisante'=>[50000,false],
    'tuteur, fenêtre limitée'=>[6000,false],
    'Master, fenêtre suffisante'=>[50000,true],
    'Master, fenêtre limitée'=>[8000,true],
]);
