<?php
declare(strict_types=1);

use Atelier\Application\{Flashcards, Fsrs7, Workspace};

it('enregistre une seule révision FSRS pour les cartes chaînées avec la note la plus faible', function () {
    $state = Workspace::initial();
    unset($state['flashcard_chains']);
    $now = time();
    $first = Flashcards::create($state, 'master', ['question'=>'Contexte', 'answer'=>'A', 'tags'=>['base']], $now)['id'];
    $second = Flashcards::create($state, 'master', ['question'=>'Application', 'answer'=>'B', 'tags'=>['suite'],
        'project'=>'electronique'], $now)['id'];
    $ids = [$first, $second];
    $chain = Flashcards::saveChain($state, ['card_ids'=>$ids], $now);
    $id = $chain['id'];
    expect(Flashcards::saveChain($state, ['card_ids'=>$ids], $now))->toBe($chain);
    expect(Flashcards::statistics($state, [], $now)['summary'])->toMatchArray(['cards'=>1, 'due'=>1, 'reviews'=>0]);
    $filtered = Flashcards::statistics($state, ['project'=>'electronique', 'tag'=>'suite'], $now);
    expect($filtered['items'][0])->toMatchArray(['id'=>$id, 'card_ids'=>$ids]);
    expect(Flashcards::statistics($state, ['project'=>'electronique', 'tag'=>'base'], $now)['items'])->toBe([]);
    expect(Flashcards::selectForToday($state, $second, 'master', 'Exercice en deux étapes', $now)['id'])->toBe($id);
    expect(Flashcards::aiReviewsToday($state, [], $now))->toMatchArray(['total'=>1, 'pending'=>1]);

    $steps = [
        ['id'=>$first, 'rating'=>'facile', 'card_version'=>1],
        ['id'=>$second, 'rating'=>'difficile', 'card_version'=>1],
    ];
    $args = compact('id', 'steps') + ['review_count'=>0, 'card_version'=>1, 'queue'=>'algorithm'];
    expect(fn() => Flashcards::review($state, ['id'=>$second, 'rating'=>'bien', 'review_count'=>0], $now))->toThrow(DomainException::class);
    expect(fn() => Flashcards::review($state, ['steps'=>[$steps[0]]] + $args, $now))->toThrow(DomainException::class);
    expect(fn() => Flashcards::review($state, ['steps'=>array_reverse($steps)] + $args, $now))->toThrow(DomainException::class);
    expect(Flashcards::chains($state, $now)[0]['review_count'])->toBe(0);

    $reviewed = Flashcards::review($state, $args, $now);
    $interval = Fsrs7::interval(Fsrs7::review(null, 2, 0), Flashcards::TARGET_RETENTION);
    expect($reviewed)->toMatchArray(['last_rating'=>'difficile', 'review_count'=>1, 'due'=>false]);
    expect(strtotime($reviewed['due_at']))->toBe($now + $interval);
    expect(Flashcards::review($state, $args, $now))->toBe($reviewed);
    expect(Flashcards::aiReviewsToday($state, [], $now)['pending'])->toBe(0);
    expect(array_column(Flashcards::deck($state, $now), 'review_count'))->toBe([0, 0]);
    $detail = Flashcards::statistics($state, ['id'=>$second], $now)['items'][0];
    expect($detail)->toMatchArray(['id'=>$second, 'chain_id'=>$id, 'question'=>'Application', 'last_rating'=>'difficile']);
    expect(array_column($detail['cards'], 'id'))->toBe($ids);
    expect($detail['recent_reviews'][0]['steps'])->toBe($steps);
});

it('valide les versions de chaque étape et rend disponibles les cartes restantes quand une chaîne disparaît', function () {
    $state = Workspace::initial();
    $now = time();
    $ids = [];
    foreach (['Première', 'Deuxième', 'Troisième'] as $question) {
        $ids[] = Flashcards::create($state, 'master', compact('question') + ['answer'=>'Réponse', 'tags'=>['test']], $now)['id'];
    }
    [$first, $second, $third] = $ids;
    $id = Flashcards::saveChain($state, ['card_ids'=>[$first, $second]], $now)['id'];
    expect(fn() => Flashcards::saveChain($state, ['card_ids'=>[$second, $third]], $now))->toThrow(DomainException::class);

    Flashcards::update($state, ['id'=>$second, 'answer'=>'Réponse corrigée']);
    $steps = [
        ['id'=>$first, 'rating'=>'bien', 'card_version'=>1],
        ['id'=>$second, 'rating'=>'echec', 'card_version'=>1],
    ];
    $args = compact('id', 'steps') + ['review_count'=>0];
    expect(fn() => Flashcards::review($state, $args, $now))->toThrow(DomainException::class);
    $steps[1]['card_version'] = 2;
    expect(Flashcards::review($state, compact('steps') + $args, $now)['last_rating'])->toBe('echec');
    Flashcards::delete($state, $second, $now);
    expect(Flashcards::chains($state, $now))->toBe([]);
    expect(Flashcards::review($state, ['id'=>$first, 'rating'=>'bien', 'review_count'=>0], $now)['last_rating'])->toBe('bien');
    $new = Flashcards::saveChain($state, ['card_ids'=>[$first, $third]], $now);
    Flashcards::deleteChain($state, $new['id'], $now);
    expect(Flashcards::chains($state, $now))->toBe([]);
    expect($state['flashcards'][$first]['review_count'])->toBe(1);
});
