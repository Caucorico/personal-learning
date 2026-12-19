<?php
declare(strict_types=1);

use Atelier\Application\{Engine, FlashcardDiscussion, Workspace};
use Atelier\Port\Model;

it('laisse un tuteur créer une carte pendant une conversation de leçon', function () {
    $tutor = $this->tool('create_agent', ['name'=>'Ada', 'role'=>'Tuteur'])['agent_id'];
    $this->app->store->change(static function (&$state) use ($tutor) {
        $state['rooms']['lesson'] = ['name'=>'Leçon', 'agent'=>$tutor, 'project'=>'electronique'];
        Workspace::message($state, 'lesson', 'user', 'J’ai compris que le courant est le même dans chaque élément en série.');
    });

    $model = new class implements Model {
        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            $context = json_decode($history[0]['content'], true, 512, JSON_THROW_ON_ERROR);
            expect($system)->toContain('de ta propre initiative', 'create_flashcard');
            expect(array_column($tools, 'name'))->toContain('create_flashcard', 'get_flashcard_stats', 'list_at_risk_flashcards',
                'list_ai_reviews_today', 'add_flashcard_to_today');
            $calls = count($history) === 1 ? [[
                'id'=>'revision', 'name'=>'create_flashcard', 'args'=>[
                    'question'=>'Comment varie le courant dans un circuit en série ?',
                    'answer'=>'Il est identique dans tous les éléments.',
                    'project'=>$context['room_project'],
                    'tags'=>['circuits'],
                ],
            ]] : [];
            return ['text'=>'', 'calls'=>$calls, 'items'=>[], 'counts'=>['input'=>50, 'output'=>12]];
        }

        public function result(string $callId, string $output): array
        {
            return ['id'=>$callId, 'output'=>$output];
        }
    };
    $engine = new Engine($this->app->store, $this->app->tools, $this->app->catalog, static fn() => $model);
    expect($engine->next())->toBeTrue();
    $cards = array_values($this->app->store->read()['flashcards']);
    expect($cards)->toHaveCount(1);
    expect($cards[0])->toMatchArray(['project'=>'electronique', 'agent'=>$tutor, 'tags'=>['circuits']]);
});

it('corrige une carte dans son fil puis transmet le commentaire suivant au Master quand le créateur est supprimé', function (bool $claimed) {
    $tutor = $this->tool('create_agent', ['name'=>'Ada', 'role'=>'Tuteur'])['agent_id'];
    $id = $this->tool('create_flashcard', ['question'=>'Le courant ?', 'answer'=>'En ampères.', 'tags'=>['circuits']], $tutor)['id'];
    $comment = $this->view->submitAction($this->app->store, 'comment_flashcard', ['id'=>$id, 'text'=>'Précise la question.']);

    $model = new class implements Model {
        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            $context = json_decode($history[0]['content'], true, 512, JSON_THROW_ON_ERROR);
            expect($context['channel'])->toBe('flashcard');
            expect(array_column($tools, 'name'))->toContain('update_flashcard', 'delete_flashcard')
                ->not->toContain('post_to_room', 'send_message');
            $id = $context['flashcard']['id'];
            $calls = [];
            $text = '';
            if ($context['message'] === 'Précise la question.') {
                expect($context['agent_id'])->not->toBe('master');
                expect($context['flashcard']['answer'])->toBe('En ampères.');
                expect($context['previous_comments'])->toBe([]);
                if (count($history) === 1) {
                    $calls[] = ['id'=>'correction', 'name'=>'update_flashcard',
                        'args'=>['id'=>$id, 'question'=>'Dans quelle unité mesure-t-on le courant ?']];
                } else {
                    $text = 'J’ai précisé la question.';
                }
            } else {
                expect($context['agent_id'])->toBe('master');
                expect($context['previous_comments'])->toBe([['user'=>'Précise la question.', 'assistant'=>'J’ai précisé la question.']]);
                expect($context['flashcard']['question'])->toBe('Dans quelle unité mesure-t-on le courant ?');
                if (count($history) === 1) {
                    $calls[] = ['id'=>'suppression', 'name'=>'delete_flashcard', 'args'=>['id'=>$id]];
                } else {
                    $text = 'La carte a été supprimée.';
                }
            }
            return ['text'=>$text, 'calls'=>$calls, 'items'=>[], 'counts'=>['input'=>50, 'output'=>12]];
        }

        public function result(string $callId, string $output): array
        {
            return ['id'=>$callId, 'output'=>$output];
        }
    };
    $engine = new Engine($this->app->store, $this->app->tools, $this->app->catalog, static fn() => $model);
    expect($engine->next())->toBeTrue();
    $thread = FlashcardDiscussion::read($this->app->store->read(), $id);
    expect($thread['messages'][1])->toMatchArray(['id'=>$comment.'-reply', 'author'=>$tutor, 'text'=>'J’ai précisé la question.']);

    $this->view->submitAction($this->app->store, 'comment_flashcard', ['id'=>$id, 'text'=>'Supprime-la finalement.']);
    $running = $claimed ? $engine->claimNext() : null;
    $this->tool('delete_agent', ['id'=>$tutor]);
    if ($running !== null) {
        expect($engine->runClaimed(...$running))->toBeNull();
    }
    expect($engine->next())->toBeTrue();
    $state = $this->app->store->read();
    $thread = FlashcardDiscussion::read($state, $id);
    expect($thread)->toMatchArray(['deleted'=>true, 'recipient'=>'Master']);
    expect($thread['messages'][1]['author_name'])->toBe('Ada');
    expect($thread['messages'][3])->toMatchArray(['author'=>'master', 'text'=>'La carte a été supprimée.']);
    expect($state['messages'])->toBe([]);
    expect($state['outbox'])->toBe([]);
})->with(['en attente'=>false, 'en cours'=>true]);
