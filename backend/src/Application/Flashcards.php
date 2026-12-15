<?php
declare(strict_types=1);

namespace Atelier\Application;

use DateTimeImmutable;
use DomainException;

final class Flashcards
{
    public const TARGET_RETENTION = 0.8;
    private const RATINGS = ['echec' => 1, 'difficile' => 2, 'bien' => 3, 'facile' => 4];
    private const PAGE_SIZE = 20;

    public static function create(array &$s, string $agent, array $arguments, int $now): array
    {
        $content = self::content($s, $arguments);
        $duplicate = self::duplicate($s, $content);
        if ($duplicate !== null) {
            return ['id' => $duplicate, 'created' => false];
        }

        $id = Workspace::id();
        $s['flashcards'][$id] = $content + [
            'agent' => $agent,
            'created_at' => self::timestamp($now),
            'due_at' => self::timestamp($now),
            'card_version' => 1,
            'review_count' => 0,
            'ratings' => array_fill_keys(array_keys(self::RATINGS), 0),
            'last_rating' => null,
            'last_reviewed_at' => null,
            'interval_seconds' => 0,
        ];

        return ['id' => $id, 'created' => true];
    }

    public static function update(array &$s, array $arguments): array
    {
        $id = $arguments['id'];
        $card = Workspace::item(self::activeCards($s), $id);
        if (count($arguments) === 1) {
            throw new DomainException('Indique au moins un champ à modifier.');
        }
        $content = self::content($s, $arguments + $card);
        $duplicate = self::duplicate($s, $content, $id);
        if ($duplicate !== null) {
            throw new DomainException('Une carte contient déjà cette question et cette réponse dans ce projet.');
        }
        $version = $card['card_version'] ?? 1;
        if ($content['question'] !== $card['question'] || $content['answer'] !== $card['answer']) {
            ++$version;
        }
        $s['flashcards'][$id] = $content + ['card_version' => $version] + $card;
        return ['id' => $id] + $content;
    }

    public static function delete(array &$s, string $id, int $now): array
    {
        $card = Workspace::item(Workspace::projectRows($s, 'flashcards'), $id);
        $deletedAt = $card['deleted_at'] ?? self::timestamp($now);
        $s['flashcards'][$id]['deleted_at'] = $deletedAt;
        return ['id' => $id, 'deleted_at' => $deletedAt];
    }

    public static function selectForToday(array &$s, string $id, string $agent, string $reason, int $now): array
    {
        $card = Workspace::item(self::activeCards($s), $id);
        $reason = Workspace::text($reason, 1200);
        $selection = self::todaySelection($card, $now);
        if ($selection !== null) {
            return ['id' => $id, 'added' => false] + $selection;
        }
        $selection = ['date' => date('Y-m-d', $now), 'agent' => $agent, 'reason' => $reason,
            'added_at' => self::timestamp($now), 'reviewed_at' => null];
        $s['flashcards'][$id]['ai_review'] = $selection;
        return ['id' => $id, 'added' => true] + $selection;
    }

    public static function review(array &$s, array $arguments, int $now): array
    {
        $id = Workspace::text($arguments['id'] ?? null, 64);
        $rating = $arguments['rating'] ?? null;
        $expected = $arguments['review_count'] ?? null;
        $queue = $arguments['queue'] ?? 'algorithm';
        $version = $arguments['card_version'] ?? null;
        if (!is_string($rating) || !isset(self::RATINGS[$rating]) || !is_int($expected) || $expected < 0
            || !in_array($queue, ['algorithm', 'ai'], true)) {
            throw new DomainException('Évaluation de révision invalide.');
        }

        $card = Workspace::item(self::activeCards($s), $id);
        if ($version !== null && $version !== ($card['card_version'] ?? 1)) {
            throw new DomainException('La carte a été modifiée. La file de révision va s’actualiser.');
        }
        if ($expected === $card['review_count'] - 1 && $card['last_rating'] === $rating) {
            return self::row($id, $card, $now);
        }
        $at = self::timestamp($now);
        $selection = self::todaySelection($card, $now);
        $aiPending = $selection !== null && $selection['reviewed_at'] === null;
        $available = $queue === 'ai' ? $aiPending : $card['due_at'] <= $at;
        if ($expected !== $card['review_count'] || !$available) {
            throw new DomainException('Cette carte a été révisée ou sa sélection a expiré. La file va s’actualiser.');
        }

        $memory = $card['memory'] ?? null;
        $elapsed = $memory === null ? 0 : $now - strtotime($card['last_reviewed_at']);
        $card['memory'] = Fsrs7::review($memory, self::RATINGS[$rating], $elapsed);
        $interval = Fsrs7::interval($card['memory'], self::TARGET_RETENTION);
        $card['review_history'][] = compact('at', 'rating', 'queue') + [
            'recall_before' => self::recallAt($memory, $elapsed),
            'previous_interval_seconds' => $card['interval_seconds'],
            'interval_seconds' => $interval,
        ];
        $card['interval_seconds'] = $interval;
        $card['due_at'] = self::timestamp($now + $interval);
        $card['last_reviewed_at'] = $at;
        $card['last_rating'] = $rating;
        ++$card['review_count'];
        ++$card['ratings'][$rating];
        if ($aiPending) {
            $card['ai_review']['reviewed_at'] = $at;
        }
        $s['flashcards'][$id] = $card;

        return self::row($id, $card, $now);
    }

    public static function deck(array $s, int $now): array
    {
        $cards = [];
        foreach (self::activeCards($s) as $id => $card) {
            $cards[] = self::row((string) $id, $card, $now);
        }
        usort($cards, static fn(array $a, array $b): int => $a['due_at'] <=> $b['due_at']);
        return $cards;
    }

    public static function statistics(array $s, array $filters, int $now): array
    {
        $id = $filters['id'] ?? null;
        $forecast = null;
        if (isset($filters['date'])) {
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $filters['date']) === 1
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $filters['date']) : false;
            if ($id === null || $date === false || $date->format('Y-m-d') !== $filters['date']
                || $filters['date'] < date('Y-m-d', $now)) {
                throw new DomainException('Pour une projection, indique l’identifiant de la carte et une date à partir d’aujourd’hui au format AAAA-MM-JJ.');
            }
            $forecast = $date->modify('+1 day')->getTimestamp() - 1;
        }
        $cards = array_reverse(self::filteredCards($s, $filters), true);
        $summary = ['cards' => count($cards), 'due' => 0, 'reviewed' => 0, 'reviews' => 0,
            'ratings' => array_fill_keys(array_keys(self::RATINGS), 0)];
        $timestamp = self::timestamp($now);
        foreach ($cards as $card) {
            $summary['due'] += (int) ($card['due_at'] <= $timestamp);
            $summary['reviewed'] += (int) ($card['review_count'] > 0);
            $summary['reviews'] += $card['review_count'];
            foreach ($card['ratings'] as $rating => $count) {
                $summary['ratings'][$rating] += $count;
            }
        }
        $page = self::page($cards, $filters, static function (string $key, array $card) use ($id, $now, $forecast): array {
            $row = self::row($key, $card, $now);
            if ($id === null) {
                unset($row['answer']);
                return $row;
            }
            $memory = $card['memory'] ?? null;
            $lastReview = $memory === null ? $now : strtotime($card['last_reviewed_at']);
            $intervals = array_map(static fn(int $grade): int =>
                Fsrs7::interval(Fsrs7::review($memory, $grade, $now - $lastReview), self::TARGET_RETENTION), self::RATINGS);
            if ($forecast !== null) {
                $row['forecast'] = ['at' => self::timestamp($forecast),
                    'recall_probability' => self::recallAt($memory, $forecast - $lastReview)];
            }
            return $row + [
                'stability_90_seconds' => $memory === null ? null : Fsrs7::interval($memory, 0.9),
                'next_intervals_seconds' => $intervals,
                'recent_reviews' => array_slice($card['review_history'] ?? [], -self::PAGE_SIZE),
            ] + self::lapseStatistics($card['review_history'] ?? []);
        });
        return ['summary' => $summary, 'target_retention' => self::TARGET_RETENTION] + $page;
    }

    public static function atRiskToday(array $s, array $filters, int $now): array
    {
        $endOfDay = strtotime('tomorrow', $now) - 1;
        $cards = array_filter(self::filteredCards($s, $filters), static fn(array $card): bool =>
            isset($card['memory']) && self::recallAt($card['memory'], $endOfDay - strtotime($card['last_reviewed_at'])) < self::TARGET_RETENTION);
        uasort($cards, static fn(array $a, array $b): int => $a['due_at'] <=> $b['due_at']);
        $page = self::page($cards, $filters, static function (string $id, array $card) use ($now, $endOfDay): array {
            $row = self::row($id, $card, $now);
            unset($row['answer']);
            return $row + ['recall_at_end_of_day' => self::recallAt($card['memory'], $endOfDay - strtotime($card['last_reviewed_at']))];
        });
        return ['date' => date('Y-m-d', $now), 'target_retention' => self::TARGET_RETENTION, 'total' => count($cards)] + $page;
    }

    public static function aiReviewsToday(array $s, array $filters, int $now): array
    {
        $cards = array_filter(self::filteredCards($s, $filters), static fn(array $card): bool => self::todaySelection($card, $now) !== null);
        uasort($cards, static fn(array $a, array $b): int => $a['ai_review']['added_at'] <=> $b['ai_review']['added_at']);
        $pending = count(array_filter($cards, static fn(array $card): bool => $card['ai_review']['reviewed_at'] === null));
        $page = self::page($cards, $filters, static function (string $id, array $card) use ($now): array {
            $row = self::row($id, $card, $now);
            unset($row['answer']);
            return $row;
        });
        return ['date' => date('Y-m-d', $now), 'total' => count($cards), 'pending' => $pending] + $page;
    }

    private static function activeCards(array $s): array
    {
        return Workspace::active(Workspace::projectRows($s, 'flashcards'));
    }

    private static function filteredCards(array $s, array $filters): array
    {
        $cards = self::activeCards($s);
        if (isset($filters['id'])) {
            $id = $filters['id'];
            $cards = [$id => Workspace::item($cards, $id)];
        }
        $project = $filters['project'] ?? null;
        $tag = isset($filters['tag']) ? self::tag($filters['tag']) : null;
        return array_filter($cards, static fn(array $card): bool =>
            ($project === null || $card['project'] === $project) && ($tag === null || in_array($tag, $card['tags'], true)));
    }

    private static function page(array $cards, array $filters, callable $present): array
    {
        $offset = 0;
        if (isset($filters['before'])) {
            $index = array_search($filters['before'], array_map('strval', array_keys($cards)), true);
            if ($index === false) {
                throw new DomainException('Curseur de révision inconnu pour ces filtres.');
            }
            $offset = $index + 1;
        }
        $slice = array_slice($cards, $offset, self::PAGE_SIZE, true);
        $items = [];
        foreach ($slice as $id => $card) {
            $items[] = $present((string) $id, $card);
        }
        $next_before = count($cards) > $offset + self::PAGE_SIZE ? (string) array_key_last($slice) : null;
        return compact('items', 'next_before');
    }

    private static function row(string $id, array $card, int $now): array
    {
        $memory = $card['memory'] ?? null;
        $elapsed = $memory === null ? 0 : $now - strtotime($card['last_reviewed_at']);
        $row = [
            'id' => $id,
            'due' => $card['due_at'] <= self::timestamp($now),
            'ai_review' => self::todaySelection($card, $now),
            'recall_probability' => self::recallAt($memory, $elapsed),
            'difficulty' => $memory['difficulty'] ?? null,
            'card_version' => $card['card_version'] ?? 1,
        ];
        unset($card['interval_seconds'], $card['memory'], $card['review_history']);
        return $row + $card;
    }

    private static function recallAt(?array $memory, int $elapsed): ?float
    {
        return $memory === null ? null : Fsrs7::recall($memory, $elapsed);
    }

    private static function lapseStatistics(array $history): array
    {
        $lapses = 0;
        $latest = null;
        $previousRating = null;
        $attempts = 0;
        foreach ($history as $review) {
            if ($review['rating'] === 'echec' && $previousRating !== null && $previousRating !== 'echec') {
                ++$lapses;
                $latest = ['at' => $review['at'], 'interval_before_seconds' => $review['previous_interval_seconds'],
                    'reviews_to_recover' => null];
                $attempts = 0;
            } elseif ($latest !== null && $latest['reviews_to_recover'] === null) {
                ++$attempts;
                if ($review['rating'] !== 'echec' && $review['interval_seconds'] >= $latest['interval_before_seconds']) {
                    $latest['reviews_to_recover'] = $attempts;
                }
            }
            $previousRating = $review['rating'];
        }
        return ['observed_lapses' => $lapses, 'last_lapse' => $latest];
    }

    private static function todaySelection(array $card, int $now): ?array
    {
        return ($card['ai_review']['date'] ?? null) === date('Y-m-d', $now) ? $card['ai_review'] : null;
    }

    private static function content(array $s, array $fields): array
    {
        $question = Workspace::text($fields['question'], 2000);
        $answer = Workspace::text($fields['answer'], 8000);
        $project = $fields['project'] ?? null;
        if ($project !== null) {
            Workspace::activeItem($s['projects'], $project);
        }
        $tags = $fields['tags'];
        if (!is_array($tags) || !array_is_list($tags) || $tags === [] || count($tags) > 10) {
            throw new DomainException('Indique entre 1 et 10 tags.');
        }
        $tags = array_values(array_unique(array_map(self::tag(...), $tags)));
        return compact('question', 'answer', 'project', 'tags');
    }

    private static function duplicate(array $s, array $content, ?string $exclude = null): ?string
    {
        foreach (self::activeCards($s) as $id => $card) {
            if ((string) $id !== $exclude && $card['project'] === $content['project']
                && $card['question'] === $content['question'] && $card['answer'] === $content['answer']) {
                return (string) $id;
            }
        }
        return null;
    }

    private static function tag(mixed $value): string
    {
        $tag = Workspace::text($value, 80);
        if (preg_match('/\p{C}/u', $tag) !== 0) {
            throw new DomainException('Tag invalide.');
        }
        return mb_strtolower($tag);
    }

    private static function timestamp(int $time): string
    {
        return gmdate(DATE_ATOM, $time);
    }
}
