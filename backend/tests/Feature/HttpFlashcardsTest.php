<?php
declare(strict_types=1);

use Atelier\Application\Flashcards;
use Tests\Support\HttpServer;

it('crée des cartes par MCP et partage les résultats des révisions web avec le Master et le tuteur', function () {
    $http = new HttpServer($this->app->dir);
    try {
        $assistant = $this->tool('create_agent', ['name'=>'Ada', 'role'=>'Tuteur'])['agent_id'];
        $token = $http->action('token', ['agent'=>$assistant])['result'];
        $call = static function (string $name, array $arguments, ?string $token = null) use ($http): array {
            $response = $token === null ? $http->rpc($name, $arguments)
                : $http->json('/mcp', 'POST', ['Authorization: Bearer '.$token], [
                    'jsonrpc'=>'2.0', 'id'=>1, 'method'=>'tools/call', 'params'=>compact('name', 'arguments'),
                ]);
            return json_decode($response['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        };

        expect($http->request('/api/flashcards', authenticate: false)['status'])->toBe(401);
        expect($http->json('/api/flashcards')['cards'])->toBe([]);
        $arguments = ['question'=>'Que mesure une résistance ?', 'answer'=>'L’opposition au passage du courant.',
            'project'=>'electronique', 'tags'=>[' Circuits ', 'circuits', 'Mesures']];
        $first = $call('create_flashcard', $arguments, $token);
        $second = $call('create_flashcard', ['question'=>'Qu’est-ce qu’un biais ?', 'answer'=>'Une erreur systématique.',
            'tags'=>['Statistiques']]);
        expect($first['created'])->toBeTrue();
        expect($call('create_flashcard', $arguments, $token))->toBe(['id'=>$first['id'], 'created'=>false]);
        $cards = array_column($http->json('/api/flashcards')['cards'], null, 'id');
        expect($cards[$first['id']])->toMatchArray(['project'=>'electronique', 'agent'=>$assistant, 'due'=>true,
            'tags'=>['circuits', 'mesures'], 'review_count'=>0]);
        expect($cards[$second['id']])->toMatchArray(['project'=>null, 'agent'=>'master', 'due'=>true]);

        $review = ['id'=>$first['id'], 'rating'=>'bien', 'review_count'=>0];
        expect($http->request('/api/action', 'POST', body: ['action'=>'review_flashcard', 'args'=>$review])['status'])->toBe(403);
        $result = $http->action('review_flashcard', $review)['result'];
        expect($result)->toMatchArray(['review_count'=>1, 'last_rating'=>'bien', 'due'=>false]);
        expect($http->action('review_flashcard', $review)['result'])->toMatchArray([
            'review_count'=>1, 'last_rating'=>'bien', 'due_at'=>$result['due_at'],
        ]);
        expect($http->action('review_flashcard', ['rating'=>'facile'] + $review))->toHaveKey('error');

        $summary = $call('get_flashcard_stats', [])['summary'];
        expect($summary)->toMatchArray(['cards'=>2, 'due'=>1, 'reviewed'=>1, 'reviews'=>1]);
        $report = $call('get_flashcard_stats', ['project'=>'electronique', 'tag'=>'CIRCUITS'], $token);
        expect($report['items'])->toHaveCount(1);
        expect($report['items'][0])->toMatchArray(['id'=>$first['id'], 'ratings'=>['echec'=>0, 'difficile'=>0, 'bien'=>1, 'facile'=>0]]);
        expect($report['items'][0])->not->toHaveKey('answer');

        $id = $first['id'];
        $updated = $call('update_flashcard', ['id'=>$id, 'project'=>null, 'question'=>'Qu’est-ce que la résistance ?'], $token);
        expect($updated)->toMatchArray(['id'=>$id, 'project'=>null, 'question'=>'Qu’est-ce que la résistance ?']);
        expect($http->action('review_flashcard', ['card_version'=>1] + $review))->toHaveKey('error');
        expect($call('add_flashcard_to_today', ['id'=>$id, 'reason'=>'Préparer la leçon.'], $token))->toMatchArray(['added'=>true, 'agent'=>$assistant]);
        expect($call('add_flashcard_to_today', ['id'=>$id, 'reason'=>'Autre raison.']))->toMatchArray(['added'=>false]);
        $selection = $call('list_ai_reviews_today', [], $token);
        expect($selection)->toMatchArray(['total'=>1, 'pending'=>1]);
        expect($selection['items'][0])->toMatchArray(['id'=>$id, 'due'=>false]);
        expect($selection['items'][0]['ai_review']['reason'])->toBe('Préparer la leçon.');
        $early = $http->action('review_flashcard', ['id'=>$id, 'rating'=>'facile', 'review_count'=>1, 'queue'=>'ai', 'card_version'=>2])['result'];
        expect($early)->toMatchArray(['review_count'=>2, 'last_rating'=>'facile']);
        expect($call('list_ai_reviews_today', [])['pending'])->toBe(0);

        $discussionPath = '/api/flashcards/'.$id.'/discussion';
        expect($http->request($discussionPath, authenticate: false)['status'])->toBe(401);
        expect($http->json($discussionPath))->toBe(['recipient'=>'Ada', 'deleted'=>false, 'messages'=>[]]);
        $this->app->store->change(static function (&$state) use ($id): void {
            unset($state['flashcards'][$id]['agent'], $state['flashcard_threads']);
        });
        expect($http->json($discussionPath)['recipient'])->toBe('Master');
        expect($http->action('update_flashcard', ['id'=>$id, 'agent'=>$assistant])['result']['agent'])->toBe($assistant);
        expect($call('update_flashcard', ['id'=>$id, 'agent'=>'master'], $token)['agent'])->toBe('master');
        expect($http->action('update_flashcard', ['id'=>$id, 'agent'=>'inconnu']))->toHaveKey('error');
        $comment = ['id'=>$id, 'text'=>'Peux-tu préciser la question ?', 'request_id'=>'review-comment'];
        expect($http->request('/api/action', 'POST', body: ['action'=>'comment_flashcard', 'args'=>$comment])['status'])->toBe(403);
        $message = $http->action('comment_flashcard', $comment)['result'];
        expect($http->action('comment_flashcard', $comment)['result'])->toBe($message);
        expect($http->json($discussionPath))->toMatchArray(['recipient'=>'Master', 'deleted'=>false]);
        expect($http->json($discussionPath)['messages'])->toHaveCount(1)
            ->and($http->json($discussionPath)['messages'][0])->toMatchArray(['id'=>$message, 'status'=>'queued']);

        $detail = $call('get_flashcard_stats', ['id'=>$id, 'date'=>date('Y-m-d', strtotime('+2 days'))], $token)['items'][0];
        expect($detail)->toMatchArray(['agent'=>'master', 'card_version'=>2, 'review_count'=>2]);
        expect($detail['next_intervals_seconds'])->toHaveKeys(['echec','difficile','bien','facile']);
        expect(array_column($detail['recent_reviews'], 'queue'))->toBe(['algorithm','ai']);
        expect($detail['forecast']['recall_probability'])->toBeLessThan($detail['recall_probability']);

        $risk = $this->app->store->change(static function (&$state): string {
            $at = time() - 300;
            $id = Flashcards::create($state, 'master', ['question'=>'À risque', 'answer'=>'Réponse', 'tags'=>['test']], $at)['id'];
            Flashcards::review($state, ['id'=>$id, 'rating'=>'echec', 'review_count'=>0], $at);
            return $id;
        });
        expect(array_column($call('list_at_risk_flashcards', [], $token)['items'], 'id'))->toBe([$risk]);

        expect($call('delete_flashcard', ['id'=>$id], $token))->toHaveKey('deleted_at');
        expect($call('list_ai_reviews_today', [])['total'])->toBe(0);
        expect(array_column($http->json('/api/flashcards')['cards'], 'id'))->not->toContain($id);
        expect(array_column($http->json('/api/flashcards')['archived_discussions'], 'id'))->toBe([$id]);
        expect($http->json($discussionPath)['deleted'])->toBeTrue();
        expect($http->action('comment_flashcard', ['request_id'=>'new'] + $comment))->toHaveKey('error');
        expect($this->app->store->read()['flashcards'][$id]['review_count'])->toBe(2);
    } finally {
        $http->stop();
    }
});

it('partage la composition et la note d’une chaîne entre la révision web et MCP', function () {
    $http = new HttpServer($this->app->dir);
    try {
        $call = static function (string $name, array $args) use ($http): array {
            $rpc = $http->rpc($name, $args);
            return json_decode($rpc['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        };
        $first = $call('create_flashcard', ['question'=>'Contexte', 'answer'=>'A', 'tags'=>['test']])['id'];
        $second = $call('create_flashcard', ['question'=>'Application', 'answer'=>'B', 'tags'=>['test']])['id'];
        $id = $call('save_flashcard_chain', ['card_ids'=>[$first, $second]])['id'];
        expect($http->action('save_flashcard_chain', ['id'=>$id, 'card_ids'=>[$second, $first]])['result'])
            ->toMatchArray(['id'=>$id, 'card_ids'=>[$second, $first]]);
        $deck = $http->json('/api/flashcards');
        expect($deck['chains'][0])->toMatchArray(['id'=>$id, 'card_ids'=>[$second, $first], 'card_version'=>2, 'due'=>true]);
        expect($call('add_flashcard_to_today', ['id'=>$first, 'reason'=>'Application'])['id'])->toBe($id);
        $steps = [
            ['id'=>$second, 'rating'=>'bien', 'card_version'=>1],
            ['id'=>$first, 'rating'=>'echec', 'card_version'=>1],
        ];
        $result = $http->action('review_flashcard', compact('id', 'steps') + [
            'review_count'=>0, 'card_version'=>2, 'queue'=>'ai',
        ])['result'];
        expect($result)->toMatchArray(['last_rating'=>'echec', 'review_count'=>1]);
        expect($call('get_flashcard_stats', compact('id'))['summary'])->toMatchArray(['cards'=>1, 'reviews'=>1]);
        expect($call('list_ai_reviews_today', [])['pending'])->toBe(0);
        expect($call('delete_flashcard_chain', compact('id')))->toHaveKey('deleted_at');
        expect($http->json('/api/flashcards')['chains'])->toBe([]);
    } finally {
        $http->stop();
    }
});
