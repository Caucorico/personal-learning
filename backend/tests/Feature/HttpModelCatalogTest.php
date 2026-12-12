<?php
declare(strict_types=1);

use Atelier\Application\{Catalog, Engine, Tools};
use Atelier\Port\Model;
use Tests\Support\HttpServer;

it('sépare les clés et permet au Master de déléguer sur le modèle de la connexion choisie', function () {
    $http = new HttpServer($this->app->dir);
    try {
        $path = '/api/model-connections';
        $keyA = 'test-key-a-only';
        $keyB = 'test-key-b-only';
        $first = $http->browserPost($path, ['name'=>'Personnel','provider'=>'openai','api_key'=>$keyA]);
        $second = $http->browserPost($path, ['name'=>'Travail','provider'=>'openai','api_key'=>$keyB]);
        expect($first)->toHaveKeys(['id','name','provider'])->and($second['id'])->not->toBe($first['id']);
        expect($http->request($path, authenticate: false)['status'])->toBe(401)
            ->and($http->request($path, 'POST', body: ['name'=>'Sans CSRF'])['status'])->toBe(403)
            ->and($http->request($path)['body'])->not->toContain($keyA, $keyB);

        $config = ['model'=>'fixture','context'=>1000,'max_output'=>100,'input_usd_per_million'=>'1',
            'output_usd_per_million'=>'2','supports_tools'=>true,'enabled'=>true];
        $firstUrl = $path.'/'.$first['id'].'/models';
        $modelA = $http->browserPost($firstUrl, $config)['id'];
        $modelB = $http->browserPost($path.'/'.$second['id'].'/models', $config)['id'];
        expect($modelA)->not->toBe($modelB);
        $disabled = $http->browserPost($firstUrl, array_replace($config, ['enabled'=>false]));
        expect($disabled['id'])->toBe($modelA);

        $tool = static fn(string $name, array $arguments = []): mixed =>
            json_decode($http->rpc($name, $arguments)['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $models = $tool('list_models');
        expect(array_keys($models))->toBe([$modelB])->and($models[$modelB]['connection_name'])->toBe('Travail');
        $http->action('settings', ['default'=>'local','cap'=>'1','period'=>'month']);
        $before = $http->json('/api/state');
        $delegation = ['model_id'=>$modelB,'prompt'=>'Préparer une synthèse'];
        expect($http->rpc('delegate_task', $delegation)['result']['isError'])->toBeTrue()
            ->and($http->rpc('delegate_task', $delegation + ['model_reason'=>'   '])['result']['isError'])->toBeTrue()
            ->and($http->json('/api/state')['missions'])->toBe($before['missions']);

        $reason = 'La consigne tient dans sa fenêtre de contexte et son tarif suffit pour une synthèse courte.';
        $mission = $tool('delegate_task', $delegation + ['model_reason'=>$reason]);
        $state = $http->json('/api/state');
        expect($state['rooms'])->toBe($before['rooms'])->and($state['agents'])->toBe($before['agents'])
            ->and($state['missions'][$mission['mission_id']]['model'])->toBe($modelB)
            ->and($state['missions'][$mission['mission_id']]['model_reason'])->toBe($reason);
        $event = $http->json('/api/events?kind=mission')['items'][0];
        expect($event['mission'])->toBe($mission['mission_id'])->and($event['details']['model_reason'])->toBe($reason);

        $configured = $state['models'];
        $catalog = new Catalog(storedModels: static fn () => $configured);
        $tools = new Tools($this->app->program, false, $catalog);
        $model = new class implements Model {
            public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
            {
                return ['text'=>'Synthèse terminée.', 'calls'=>[], 'items'=>[], 'counts'=>['input'=>50,'output'=>12]];
            }

            public function result(string $callId, string $output): array
            {
                return [];
            }
        };
        $resolved = [];
        $engine = new Engine($this->app->store, $tools, $catalog,
            static function (string $provider, ?string $connection) use ($model, &$resolved): Model {
                $resolved = [$provider,$connection];
                return $model;
            });
        expect($engine->next())->toBeTrue()->and($resolved)->toBe(['openai',$second['id']]);
        $result = $this->app->store->read()['missions'][$mission['mission_id']];
        expect($result['status'])->toBe('done')->and($result['result'])->toContain('Synthèse terminée.');
    } finally {
        $http->stop();
    }
});

it('reprend le catalogue historique sans changer les identifiants ni écraser les réglages enregistrés', function () {
    $model = ['provider'=>'openai','model'=>'historical','context'=>1000,'max_output'=>100,
        'input_usd_per_million'=>'1','output_usd_per_million'=>'2'];
    $http = new HttpServer($this->app->dir, ['MODEL_CATALOG'=>json_encode([$model], JSON_THROW_ON_ERROR),
        'OPENAI_API_KEY'=>'test-legacy-key','MISTRAL_API_KEY'=>'','ANTHROPIC_API_KEY'=>'']);
    try {
        expect($http->console('atelier:models:import-environment'))->toBe(0);
        $connection = $http->json('/api/model-connections')[0];
        expect($http->json('/api/state')['models']['openai/historical']['connection_id'])->toBe($connection['id']);
        $http->browserPost('/api/model-connections', ['id'=>$connection['id'],'name'=>'Projet de test','api_key'=>'new-test-key']);
        $updated = $http->browserPost('/api/model-connections/'.$connection['id'].'/models',
            $model + ['enabled'=>false,'supports_tools'=>true]);
        expect($updated['id'])->toBe('openai/historical')
            ->and($http->console('atelier:models:import-environment'))->toBe(0)
            ->and($http->json('/api/model-connections')[0]['name'])->toBe('Projet de test')
            ->and($http->json('/api/state')['models']['openai/historical']['enabled'])->toBeFalse();
    } finally {
        $http->stop();
    }
});
