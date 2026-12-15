<?php
declare(strict_types=1);

namespace Atelier\Application;

final class Fsrs7
{
    private const DAY = 86400;
    private const MIN_STABILITY = 0.0001;
    private const MAX_STABILITY = 36500;

    // FSRS-7 equations and default weights from Open Spaced Repetition.
    // https://github.com/open-spaced-repetition/awesome-fsrs/wiki/The-Algorithm#fsrs-7
    private const WEIGHTS = [
        0.1104, 2.2395, 3.9221, 11.7841, 6.1686, 0.6457, 3.6807, 1.9795, 0, 1.3826, 0.7024,
        0.5999, 0.8146, 0.6398, 1, 1.3207, 0.6707, 3.8668, 0.4416, 0.0934, 1.8631, 0.6162,
        1.0869, 0.1567, 0.0801, 0.2421, 0.9464, 0.1433, 0.7145, 0, 0.5667, 0.3734, 0.5333, 0.3048,
    ];

    public static function recall(array $memory, int $elapsedSeconds): float
    {
        return self::probability(self::curve($memory), max(0, $elapsedSeconds) / self::DAY);
    }

    public static function interval(array $memory, float $target): int
    {
        $curve = self::curve($memory);
        $earliest = 0;
        $latest = self::MAX_STABILITY * self::DAY;
        while ($latest - $earliest > 1) {
            $middle = intdiv($earliest + $latest, 2);
            if (self::probability($curve, $middle / self::DAY) < $target) {
                $latest = $middle;
            } else {
                $earliest = $middle;
            }
        }
        return $latest;
    }

    public static function review(?array $memory, int $grade, int $elapsedSeconds): array
    {
        $w = self::WEIGHTS;
        if ($memory === null) {
            $long = $w[$grade - 1];
            $short = 0.8 * $long;
            $difficulty = self::initialDifficulty($grade);
        } else {
            $days = max(0, $elapsedSeconds) / self::DAY;
            $curve = self::curve($memory);
            $recall = self::probability($curve, $days);
            $difficulty = $memory['difficulty'];
            $long = self::nextStability($memory['long'], $difficulty, $recall, $grade, 7);
            $short = self::nextStability($memory['short'], $difficulty, self::traceRecall($curve['short'], $days), $grade, 15);
            $delta = $w[6] * (3 - $grade) * (10 - $difficulty) / 9;
            if ($grade === 1) {
                $short = min($short, 0.8 * $long);
                $delta *= $recall + 0.1;
            }
            $difficulty = 0.99 * ($difficulty + $delta) + 0.01 * self::initialDifficulty(4);
        }
        return [
            'long' => max(self::MIN_STABILITY, min(self::MAX_STABILITY, round($long, 8))),
            'short' => max(self::MIN_STABILITY, min(self::MAX_STABILITY, round($short, 8))),
            'difficulty' => max(1.0, min(10.0, round($difficulty, 8))),
        ];
    }

    private static function initialDifficulty(int $grade): float
    {
        return self::WEIGHTS[4] + 1 - exp(self::WEIGHTS[5] * ($grade - 1));
    }

    private static function nextStability(float $stability, float $difficulty, float $recall, int $grade, int $offset): float
    {
        $w = self::WEIGHTS;
        if ($grade === 1) {
            $afterLapse = $w[$offset + 3] * expm1(log1p($stability) * $w[$offset + 4])
                * exp((1 - $recall) * $w[$offset + 5]);
            return min($stability, $afterLapse);
        }
        $modifier = match ($grade) {
            2 => $w[$offset + 6],
            4 => $w[$offset + 7],
            default => 1,
        };
        $growth = exp($w[$offset] - 1.5) * (11 - $difficulty) * $stability ** (-$w[$offset + 1])
            * expm1((1 - $recall) * $w[$offset + 2]) * $modifier;
        return $stability * (1 + $growth);
    }

    private static function curve(array $memory): array
    {
        $w = self::WEIGHTS;
        $difficulty = $memory['difficulty'] - 5;
        $shortDecay = max(0.01, min(0.95, $w[23] * $memory['short'] ** ($w[33] - 0.3)));
        $shortWeight = $w[27] * $memory['short'] ** (-$w[29]);
        $longWeight = $w[28] * $memory['long'] ** $w[30] * exp($difficulty * ($w[31] - 0.5));
        return [
            'short' => [
                'decay' => $shortDecay,
                'scale' => expm1(min(60, -log($w[25]) / $shortDecay)) / $memory['short'],
            ],
            'long' => [
                'decay' => $w[24],
                'scale' => expm1(-log($w[26]) / $w[24]) * exp($difficulty * ($w[32] - 0.3)) / $memory['long'],
            ],
            'short_share' => $shortWeight / ($shortWeight + $longWeight),
        ];
    }

    private static function probability(array $curve, float $days): float
    {
        $short = self::traceRecall($curve['short'], $days);
        $long = self::traceRecall($curve['long'], $days);
        return 0.00001 + 0.99998 * ($short * $curve['short_share'] + $long * (1 - $curve['short_share']));
    }

    private static function traceRecall(array $trace, float $days): float
    {
        return (1 + $trace['scale'] * $days) ** (-$trace['decay']);
    }
}
