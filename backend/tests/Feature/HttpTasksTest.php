<?php
declare(strict_types=1);

use Tests\Support\HttpServer;

beforeEach(function () {
    $this->http = new HttpServer($this->app->dir);
});

afterEach(function () {
    ($this->http ?? null)?->stop();
});

it('gère les tâches d’un ancien atelier depuis le navigateur et MCP', function () {
    $this->app->store->change(static function (&$state) {
        unset($state['tasks']);
    });

    $state = $this->http->json('/api/state');
    expect($state['tasks'])->toBeEmpty();
    $id = $this->http->action('task', ['title'=>'Relire les notes', 'notes'=>'Vérifier le montage',
        'due_date'=>'2028-02-29', 'project'=>'electronique'])['result']['task'];
    $independent = $this->http->action('task', ['title'=>'Corriger le carnet'])['result']['task'];
    $response = $this->http->rpc('list_tasks', ['project'=>'electronique']);
    $tasks = json_decode($response['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

    expect($tasks)->toHaveCount(1);
    expect($tasks[0])->toMatchArray(['id'=>$id, 'status'=>'todo', 'notes'=>'Vérifier le montage',
        'due_date'=>'2028-02-29', 'project'=>'electronique', 'title'=>'Relire les notes']);
    expect($this->http->rpc('save_task', ['id'=>$id, 'status'=>'done'])['result'])->not->toHaveKey('isError');
    $changed = $this->http->json('/api/state');
    expect($changed['tasks'][$id])->toMatchArray(['status'=>'done', 'project'=>'electronique', 'due_date'=>'2028-02-29']);
    expect($changed['tasks'][$independent])->toMatchArray(['status'=>'todo', 'project'=>null, 'due_date'=>null]);
    expect($changed['agenda'])->toBe($state['agenda']);
    expect($changed['projects'])->toBe($state['projects']);

    $this->http->action('task', ['id'=>$id, 'status'=>'todo', 'notes'=>'', 'due_date'=>'', 'project'=>'']);
    expect($this->http->json('/api/state')['tasks'][$id])->toMatchArray([
        'title'=>'Relire les notes', 'status'=>'todo', 'notes'=>'', 'due_date'=>null, 'project'=>null,
    ]);
    $this->http->action('delete_task', ['id'=>$id]);
    expect($this->http->json('/api/state')['tasks'])->not->toHaveKey($id);
    expect($this->app->store->read()['tasks'][$id])->toHaveKey('deleted_at');
});

it('valide la tâche et la conserve après la suppression de son projet', function () {
    foreach ([[], ['due_date'=>'2026-02-29'], ['status'=>'inconnu'], ['project'=>'absent']] as $invalid) {
        $arguments = $invalid ? $invalid + ['title'=>'Réviser le montage'] : [];
        expect($this->http->action('task', $arguments))->toHaveKey('error');
    }

    expect($this->http->json('/api/state')['tasks'])->toBeEmpty();
    $project = $this->http->action('project', ['title'=>'Électricité', 'goal'=>'Comprendre le montage'])['result']['project'];
    $id = $this->http->action('task', ['title'=>'Réviser le montage', 'project'=>$project])['result']['task'];
    $this->http->action('delete_project', ['id'=>$project]);

    $state = $this->http->json('/api/state');
    expect($state['projects'])->not->toHaveKey($project);
    expect($state['tasks'][$id])->toMatchArray(['title'=>'Réviser le montage', 'project'=>null]);
});
