<?php
declare(strict_types=1);

use Atelier\Application\{Engine, Workspace};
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
