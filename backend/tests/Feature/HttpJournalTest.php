<?php
declare(strict_types=1);

use Atelier\Application\Workspace;
use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

describe('journal paginé', function () {
    beforeEach(function () {
        $this->app->store->change(static function (&$state) {
            Workspace::event($state, 'erreur', 'Ancienne erreur réseau');
            for ($n = 1; $n <= 220; ++$n) {
                Workspace::event($state, 'outil', 'Opération '.$n);
            }
            Workspace::event($state, 'erreur', 'Échec de l’exécution', 'iris', details: ['error' => 'Accès refusé', 'code' => 403]);
        });
    });

    it('parcourt tout le journal du plus récent au plus ancien, sans décalage entre les pages', function () {
        $first = $this->http->json('/api/events');
        $last = $this->http->json('/api/events?page=999');

        expect($first['total'])->toBe(222);
        expect($first['items'])->toHaveCount(15);
        expect($first['items'][0]['id'])->toBe(222);
        expect($last['page'])->toBe(15);
        expect(end($last['items'])['text'])->toBe('Ancienne erreur réseau');

        $this->app->store->change(static fn (&$state) => Workspace::event($state, 'réveil', 'Nouvel événement'));
        $second = $this->http->json('/api/events?page=2&until='.$first['until']);

        expect($second['total'])->toBe(222);
        expect($second['latest'])->toBe(223);
        expect($second['items'][0]['id'])->toBe(end($first['items'])['id'] - 1);
    });

    it('combine les filtres par type, assistant et texte', function () {
        $found = $this->http->json('/api/events?'.http_build_query(['kind' => 'erreur', 'agent' => 'iris', 'q' => 'REFUSÉ']));
        $none = $this->http->json('/api/events?kind=outil&agent=iris&page=3');
        $older = $this->http->json('/api/events?q='.rawurlencode('erreur réseau'));

        expect($found['total'])->toBe(1);
        expect($found['items'][0]['details']['code'])->toBe(403);
        expect($older['total'])->toBe(1);
        expect($none['items'])->toBeEmpty();
        expect($none['page'])->toBe(1);
    });

    it('valide la pagination et limite l’aperçu de l’accueil', function () {
        $invalid = $this->http->request('/api/events?page=-1');
        $preview = $this->http->json('/api/state?events=preview');

        expect($invalid['status'])->toBe(400);
        expect($preview['events'])->toHaveCount(4);
    });
});

it('permet de rechercher les arguments d’une action web et de lire le détail sur demande', function () {
    $arguments = ['title' => 'Projet de test', 'goal' => 'Objectif visible dans le détail'];
    $saved = $this->http->action('project', $arguments);
    $log = $this->http->json('/api/events?kind=outil&q='.rawurlencode($arguments['goal']));
    $event = $log['items'][0];
    $trace = $this->http->json('/api/events/'.$event['id'].'/trace');

    expect($event['details']['source'])->toBe('Interface web');
    expect($event['has_trace'])->toBeTrue();
    expect(json_encode($event, JSON_THROW_ON_ERROR))->not->toContain('Objectif visible');
    expect($trace['arguments'])->toBe($arguments);
    expect($trace['response'])->toBe($saved['result']);
});

it('restitue les arguments et la réponse MCP sans exposer le jeton', function () {
    $response = $this->http->rpc('get_schedule', id: 27);
    $event = $this->http->json('/api/events?kind=mcp')['items'][0];
    $payload = $this->http->request('/api/events/'.$event['id'].'/trace')['body'];
    $trace = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);

    expect($trace->arguments)->toBeInstanceOf(stdClass::class);
    expect((array) $trace->arguments)->toBeEmpty();
    expect($trace->response)->toBe(json_decode($response['result']['content'][0]['text'], false, 512, JSON_THROW_ON_ERROR));
    expect($event['details']['call_id'])->toBe(27);
    expect($event['details']['description'])->not->toBeEmpty();
    expect($event['details'])->not->toHaveKey('model_call');
    expect($payload)->not->toContain('http-test-only');
});

it('conserve les arguments et la cause d’une erreur MCP', function () {
    $arguments = ['title' => 'Incomplet'];
    $response = $this->http->rpc('save_project', $arguments);
    $event = $this->http->json('/api/events?kind=erreur&q=save_project')['items'][0];
    $trace = $this->http->json('/api/events/'.$event['id'].'/trace');

    expect($response['result']['isError'])->toBeTrue();
    expect($trace['arguments'])->toBe($arguments);
    expect($trace['response']['error'])->toBe($event['details']['error']);
});

it('renvoie 404 pour les anciens événements dépourvus de trace', function () {
    $this->app->store->change(static function (&$state) {
        Workspace::event($state, 'erreur', 'Ancienne erreur réseau');
        Workspace::event($state, 'ia', 'Ancien appel IA', details: ['model_call' => 'ancien']);
    });
    $oldCall = $this->http->json('/api/events?kind=ia')['items'][0];

    expect($oldCall['has_trace'])->toBeFalse();
    expect($this->http->request('/api/events/'.$oldCall['id'].'/trace')['status'])->toBe(404);
    expect($this->http->request('/api/events/1/trace')['status'])->toBe(404);
});
