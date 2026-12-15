<?php
declare(strict_types=1);

use Atelier\Application\{Flashcards, Fsrs7, Workspace};

it('programme la prochaine révision au passage sous le seuil FSRS-7', function (string $rating, int $grade) {
    $state = Workspace::initial();
    unset($state['flashcards']);
    $now = 1800000000;
    $id = Flashcards::create($state, 'master', ['question'=>'Recto', 'answer'=>'Verso', 'tags'=>['exemple']], $now)['id'];

    $first = Flashcards::review($state, compact('id', 'rating') + ['review_count'=>0], $now);
    $delay = Fsrs7::interval(Fsrs7::review(null, $grade, 0), Flashcards::TARGET_RETENTION);
    expect(strtotime($first['due_at']))->toBe($now + $delay);
    expect(Flashcards::deck($state, $now + $delay - 1)[0]['due'])->toBeFalse();
    expect(Flashcards::deck($state, $now + $delay)[0]['due'])->toBeTrue();
    $next = Flashcards::review($state, compact('id', 'rating') + ['review_count'=>1], $now + $delay);
    expect($next['ratings'][$rating])->toBe(2);
})->with([
    'échec'=>['echec', 1],
    'difficile'=>['difficile', 2],
    'bien'=>['bien', 3],
    'facile'=>['facile', 4],
]);

it('conserve les totaux lors de la pagination des statistiques', function () {
    $state = Workspace::initial();
    $now = 1800000000;
    for ($i = 1; $i <= 21; ++$i) {
        Flashcards::create($state, 'master', ['question'=>"Recto $i", 'answer'=>'Verso', 'tags'=>['exemple']], $now);
    }

    $first = Flashcards::statistics($state, [], $now);
    $last = Flashcards::statistics($state, ['before'=>$first['next_before']], $now);
    expect($first['items'])->toHaveCount(20);
    expect($last['items'])->toHaveCount(1);
    expect($last['items'][0]['question'])->toBe('Recto 1');
    expect($last['summary'])->toBe($first['summary']);
    expect($last['next_before'])->toBeNull();
});

it('détermine les cartes à risque avant minuit dans le fuseau de l’atelier', function () {
    $previousZone = date_default_timezone_get();
    date_default_timezone_set('Europe/Paris');
    try {
        $state = Workspace::initial();
        $now = strtotime('2026-03-29 23:59:35');
        $ids = [];
        foreach (['En retard'=>-60, 'Avant minuit'=>-20, 'Après minuit'=>0] as $question => $offset) {
            $id = Flashcards::create($state, 'master', compact('question') + ['answer'=>'Verso', 'tags'=>['test']], $now - 100)['id'];
            Flashcards::review($state, compact('id') + ['rating'=>'echec', 'review_count'=>0], $now + $offset);
            $ids[] = $id;
        }
        Flashcards::create($state, 'master', ['question'=>'Nouvelle', 'answer'=>'Verso', 'tags'=>['test']], $now);
        $risks = Flashcards::atRiskToday($state, [], $now);
        expect($risks['date'])->toBe('2026-03-29');
        expect(array_column($risks['items'], 'id'))->toBe(array_slice($ids, 0, 2));
        expect($risks['items'][1]['due'])->toBeFalse();
        expect($risks['items'][1]['recall_at_end_of_day'])->toBeLessThan(0.8);
    } finally {
        date_default_timezone_set($previousZone);
    }
});

it('retrouve l’échéance et les notes des anciennes cartes avant leur première révision FSRS', function () {
    $state = Workspace::initial();
    $now = 1800000000;
    $id = Flashcards::create($state, 'master', ['question'=>'Recto', 'answer'=>'Verso', 'tags'=>['test']], $now - 86400)['id'];
    $state['flashcards'][$id] = [
        'due_at'=>gmdate(DATE_ATOM, $now), 'last_reviewed_at'=>gmdate(DATE_ATOM, $now - 86400),
        'last_rating'=>'bien', 'interval_seconds'=>86400, 'review_count'=>1,
        'ratings'=>['echec'=>0, 'difficile'=>0, 'bien'=>1, 'facile'=>0],
    ] + $state['flashcards'][$id];
    unset($state['flashcards'][$id]['card_version']);
    $legacy = Flashcards::deck($state, $now)[0];
    expect($legacy)->toMatchArray(['due'=>true, 'recall_probability'=>null, 'review_count'=>1]);

    $reviewed = Flashcards::review($state, compact('id') + ['rating'=>'bien', 'review_count'=>1], $now);
    expect($reviewed['ratings']['bien'])->toBe(2);
    expect($reviewed['recall_probability'])->toBeGreaterThan(0.99);
    $detail = Flashcards::statistics($state, compact('id'), $now)['items'][0];
    expect($detail['recent_reviews'])->toHaveCount(1);
    expect($detail['recent_reviews'][0]['recall_before'])->toBeNull();
});

it('expire la sélection IA à minuit et la clôture quand la carte est évaluée dans l’autre file', function () {
    $state = Workspace::initial();
    $now = strtotime('2026-12-15 18:00');
    $tomorrow = strtotime('tomorrow', $now);
    $id = Flashcards::create($state, 'master', ['question'=>'Recto', 'answer'=>'Verso', 'tags'=>['test']], $now)['id'];
    Flashcards::selectForToday($state, $id, 'master', 'Séance du jour', $now);
    expect(Flashcards::aiReviewsToday($state, [], $tomorrow)['total'])->toBe(0);
    expect(fn() => Flashcards::review($state, ['id'=>$id, 'rating'=>'bien', 'review_count'=>0, 'queue'=>'ai'], $tomorrow))
        ->toThrow(DomainException::class);
    Flashcards::selectForToday($state, $id, 'master', 'Séance du lendemain', $tomorrow);

    $reviewed = Flashcards::review($state, compact('id') + ['rating'=>'bien', 'review_count'=>0, 'queue'=>'algorithm'], $tomorrow);
    expect($reviewed['ai_review']['reviewed_at'])->toBe(gmdate(DATE_ATOM, $tomorrow));
    expect(Flashcards::aiReviewsToday($state, [], $tomorrow))->toMatchArray(['total'=>1, 'pending'=>0]);
    expect(fn() => Flashcards::review($state, ['id'=>$id, 'rating'=>'bien', 'review_count'=>1, 'queue'=>'ai'], $tomorrow))
        ->toThrow(DomainException::class);
});

it('mesure le retour à l’intervalle qui précédait un oubli', function () {
    $state = Workspace::initial();
    $now = 1800000000;
    $id = Flashcards::create($state, 'master', ['question'=>'Recto', 'answer'=>'Verso', 'tags'=>['test']], $now)['id'];
    $learned = Flashcards::review($state, ['id'=>$id, 'rating'=>'difficile', 'review_count'=>0], $now);
    $forgottenAt = strtotime($learned['due_at']);
    $forgotten = Flashcards::review($state, ['id'=>$id, 'rating'=>'echec', 'review_count'=>1], $forgottenAt);

    $detail = Flashcards::statistics($state, ['id'=>$id], $forgottenAt)['items'][0];
    expect($detail['observed_lapses'])->toBe(1);
    expect($detail['last_lapse'])->toBe([
        'at'=>gmdate(DATE_ATOM, $forgottenAt), 'interval_before_seconds'=>$forgottenAt - $now, 'reviews_to_recover'=>null,
    ]);

    $testedAt = strtotime($forgotten['due_at']);
    $recovering = Flashcards::review($state, ['id'=>$id, 'rating'=>'facile', 'review_count'=>2], $testedAt);
    expect(Flashcards::statistics($state, ['id'=>$id], $testedAt)['items'][0]['last_lapse']['reviews_to_recover'])->toBeNull();
    $testedAgainAt = strtotime($recovering['due_at']);
    Flashcards::review($state, ['id'=>$id, 'rating'=>'facile', 'review_count'=>3], $testedAgainAt);
    expect(Flashcards::statistics($state, ['id'=>$id], $testedAgainAt)['items'][0]['last_lapse']['reviews_to_recover'])->toBe(2);
});
