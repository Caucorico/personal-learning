<?php
declare(strict_types=1);

use Atelier\Application\Fsrs7;

it('reproduit les états et les rappels de ts-fsrs 6.0.0 avec le modèle FSRS-7', function () {
    // Reference sequence includes a same-day review, a lapse, and a late review.
    $steps = [
        [0, 3, null, ['long'=>3.9221, 'short'=>3.13768, 'difficulty'=>3.53072398]],
        [21600, 2, 0.9511589577, ['long'=>6.03711298, 'short'=>63.97539236, 'difficulty'=>6.11697781]],
        [1080000, 1, 0.8561314184, ['long'=>1.75611987, 'short'=>0.75539474, 'difficulty'=>9.06446512]],
        [1728, 3, 0.8858303934, ['long'=>2.69492207, 'short'=>12.79891947, 'difficulty'=>8.97612047]],
        [2376000, 4, 0.6808343767, ['long'=>7.581762, 'short'=>97.32069107, 'difficulty'=>8.47411399]],
    ];
    $memory = null;
    foreach ($steps as [$elapsed, $rating, $recall, $expected]) {
        if ($recall !== null) {
            expect(Fsrs7::recall($memory, $elapsed))->toEqualWithDelta($recall, 1e-8);
        }
        $memory = Fsrs7::review($memory, $rating, $elapsed);
        foreach ($expected as $key => $value) {
            expect($memory[$key])->toEqualWithDelta($value, 1e-7);
        }
        $interval = Fsrs7::interval($memory, 0.8);
        expect(Fsrs7::recall($memory, $interval - 1))->toBeGreaterThanOrEqual(0.8);
        expect(Fsrs7::recall($memory, $interval))->toBeLessThan(0.8);
    }
});
