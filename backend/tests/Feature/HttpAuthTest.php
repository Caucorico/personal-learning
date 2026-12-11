<?php
declare(strict_types=1);

use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('réserve les lectures et les actions web à une session authentifiée', function () {
    $page = $this->http->request('/');
    $headers = [HttpServer::cookie($page), HttpServer::csrf($page)];
    expect($page['body'])->toContain('data-username=""');

    foreach (['/api/state', '/ap%69/state', '/api/agenda', '/api/events', '/api/statistics', '/api/work'] as $path) {
        expect($this->http->request($path, headers: $headers, authenticate: false)['status'])->toBe(401);
    }
    $action = $this->http->request('/api/action', 'POST', $headers, ['action' => 'wake'], authenticate: false);
    expect($action['status'])->toBe(401);
    expect($this->http->rpc('get_usage'))->toHaveKey('result');
});

it('vérifie les identifiants, renouvelle la session et la révoque à la déconnexion', function () {
    $password = 'une phrase de passe personnelle';
    $this->http->createUser('camille', $password);
    $credentials = ['username' => 'Camille', 'password' => $password];
    $page = $this->http->request('/');
    $guestCookie = HttpServer::cookie($page);
    $guestCsrf = HttpServer::csrf($page);

    expect($this->http->request('/auth/login', 'POST', [$guestCookie], $credentials)['status'])->toBe(403);
    $wrongPassword = $this->http->request('/auth/login', 'POST', [$guestCookie, $guestCsrf], ['password' => 'incorrect'] + $credentials);
    $unknownUser = $this->http->request('/auth/login', 'POST', [$guestCookie, $guestCsrf], ['username' => 'inconnu'] + $credentials);
    expect($wrongPassword['status'])->toBe(401);
    expect($unknownUser['status'])->toBe(401);
    expect($unknownUser['body'])->toBe($wrongPassword['body']);

    $login = $this->http->request('/auth/login', 'POST', [$guestCookie, $guestCsrf], $credentials);
    expect($login['status'])->toBe(200);
    $userCookie = HttpServer::cookie($login);
    expect($userCookie)->not->toBe($guestCookie);
    expect($this->http->request('/api/state', headers: [$guestCookie], authenticate: false)['status'])->toBe(401);
    expect($this->http->request('/api/state', headers: [$userCookie], authenticate: false)['status'])->toBe(200);

    $page = $this->http->request('/', headers: [$userCookie]);
    $userCsrf = HttpServer::csrf($page);
    expect($page['body'])->toContain('data-username="camille"');
    expect($userCsrf)->not->toBe($guestCsrf);
    expect($this->http->request('/auth/logout', 'POST', [$userCookie, $guestCsrf])['status'])->toBe(403);
    expect($this->http->request('/auth/logout', 'POST', [$userCookie, $userCsrf])['status'])->toBe(200);
    expect($this->http->request('/api/state', headers: [$userCookie], authenticate: false)['status'])->toBe(401);
});

it('limite les tentatives de connexion même après un changement de session', function () {
    $page = $this->http->request('/');
    $headers = [HttpServer::cookie($page), HttpServer::csrf($page)];

    for ($attempt = 0; $attempt < 10; ++$attempt) {
        $response = $this->http->request('/auth/login', 'POST', $headers, ['username' => 'inconnu', 'password' => 'incorrect']);
        expect($response['status'])->toBe(401);
    }

    $anotherPage = $this->http->request('/');
    $response = $this->http->request('/auth/login', 'POST', [HttpServer::cookie($anotherPage), HttpServer::csrf($anotherPage)], [
        'username' => 'autre',
        'password' => 'incorrect',
    ]);
    expect($response['status'])->toBe(429);
    expect($response['headers'])->toContain('Retry-After: 60');
});
