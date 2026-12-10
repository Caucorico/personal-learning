<?php
declare(strict_types=1);

namespace Atelier\Application;

use DateTimeImmutable;
use DomainException;

final class Agenda
{
    public const MAX_DURATION_MINUTES = 525600;
    private const DEFAULT_DURATION_MINUTES = 30;
    private const DEFAULT_COLOR = '#dfead7';

    public static function time(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new DomainException('Date locale attendue au format AAAA-MM-JJTHH:MM.');
        }
        return $value;
    }

    public static function save(array &$s, array $a): string
    {
        $id = $a['id'] ?? Workspace::id();
        $slot = isset($a['id']) ? Workspace::activeItem($s['agenda'],$id) : [];
        $now = (new DateTimeImmutable('+1 minute'))->format('Y-m-d\TH:i');
        $start = self::time($a['start']);
        self::assertFuture($start,$now);
        if ($slot) {
            self::assertFuture($slot['start'],$now);
            foreach ($slot['exceptions'] as $original=>$replacement) {
                $exception = self::exception($replacement);
                if (empty($exception['skip'])) {
                    self::assertFuture($exception['start'] ?? self::scheduledAt($slot,$original),$now);
                }
            }
        }
        $project = $a['project'] ?? null;
        if ($project) {
            Workspace::activeItem($s['projects'],$project);
        }
        $repeat = $a['repeat'] ?? 'once';
        if (!in_array($repeat,['once','daily','weekly'],true)) {
            throw new DomainException('Récurrence inconnue.');
        }
        $defaults = $slot ?: ['duration_minutes'=>self::DEFAULT_DURATION_MINUTES];
        $s['agenda'][$id] = array_replace($defaults,self::fields($a),[
            'start'=>$start,'repeat'=>$repeat,'project'=>$project,'exceptions'=>$slot['exceptions'] ?? [],
        ]);
        return $id;
    }

    public static function edit(array &$s, array $a): string
    {
        $id = $a['id'];
        $slot = Workspace::activeItem($s['agenda'],$id);
        $original = self::time($a['original']);
        $exception = self::occurrenceException($slot,$original);
        $scheduled = self::scheduledAt($slot,$original);

        $now = (new DateTimeImmutable('+1 minute'))->format('Y-m-d\TH:i');
        $current = self::occurrence($id,$slot,$original,$scheduled,$exception);
        self::assertFuture($current['start'],$now);
        $updates = self::fields($a);
        if (isset($a['start'])) {
            $updates['start'] = self::time($a['start']);
            self::assertFuture($updates['start'],$now);
        }
        if (!in_array($a['scope'],['occurrence','following'],true)) {
            throw new DomainException('Périmètre de modification inconnu.');
        }
        $following = $a['scope'] === 'following' && $slot['repeat'] !== 'once';
        $changes = array_diff_assoc($updates,$current);
        if ($following) {
            $defaults = self::occurrence($id,$slot,$original,$scheduled,[]);
            $changes += array_diff_assoc($updates,$defaults);
        }
        if (!$changes) {
            return $id;
        }
        if (!$following) {
            $s['agenda'][$id]['exceptions'][$original] = array_replace($exception,$changes);
            return $id;
        }

        // An occurrence moved forward can be editable even when its original time has passed.
        // Keep the regular occurrences before now in the old segment.
        $cut = self::firstUnelapsedOriginal($slot,$original,$now);
        $offset = self::daysBetween($original,$cut);
        if ($cut !== $original) {
            $slot['exceptions'][$original] = array_replace($exception,$changes);
        }
        if (isset($slot['until']) && $cut >= $slot['until']) {
            $s['agenda'][$id] = $slot;
            return $id;
        }

        $next = array_replace($slot,$changes,[
            'anchor'=>$cut,
            'start'=>isset($changes['start']) ? self::shiftDays($changes['start'],$offset) : self::scheduledAt($slot,$cut),
            'series'=>$slot['series'] ?? $id,
            'exceptions'=>[],
        ]);
        $slot['until'] = $cut;
        foreach ($slot['exceptions'] as $date=>$override) {
            if ($date < $cut) {
                continue;
            }
            $override = self::exception($override);
            if (empty($override['skip']) && ($override['start'] ?? self::scheduledAt($slot,$date)) < $now) {
                $next['exceptions'][$date] = ['skip'=>true];
                continue;
            }
            unset($slot['exceptions'][$date]);
            if ($date === $original) {
                $override = array_diff_key($override,$changes);
            }
            if ($override) {
                $next['exceptions'][$date] = $override;
            }
        }
        $nextId = Workspace::id();
        $s['agenda'][$id] = $slot;
        $s['agenda'][$nextId] = $next;
        return $nextId;
    }

    public static function delete(array &$s, array $a): string
    {
        $id = $a['id'];
        $slot = Workspace::activeItem($s['agenda'],$id);
        $original = self::time($a['original']);
        $exception = self::occurrenceException($slot,$original);
        $now = (new DateTimeImmutable('+1 minute'))->format('Y-m-d\TH:i');
        self::assertFuture($exception['start'] ?? self::scheduledAt($slot,$original),$now);
        if (!in_array($a['scope'],['occurrence','following'],true)) {
            throw new DomainException('Périmètre de suppression inconnu.');
        }

        if ($slot['repeat'] === 'once') {
            $s['agenda'][$id]['deleted_at'] = date(DATE_ATOM);
        } elseif ($a['scope'] === 'occurrence') {
            $s['agenda'][$id]['anchor'] ??= $slot['start'];
            $s['agenda'][$id]['exceptions'][$original] = ['skip'=>true]+$exception;
        } else {
            self::deleteFollowing($s['agenda'],$slot['series'] ?? $id,$original,$now);
        }
        return $id;
    }

    private static function deleteFollowing(array &$agenda, string $series, string $original, string $now): void
    {
        foreach (Workspace::active($agenda) as $id=>$slot) {
            if (($slot['series'] ?? (string)$id) !== $series) {
                continue;
            }
            $anchor = $slot['anchor'] ?? $slot['start'];
            $cut = self::firstUnelapsedOriginal($slot,max($original,$anchor),$now);
            if (!isset($slot['until']) || $cut < $slot['until']) {
                $slot['until'] = $cut;
                $slot['anchor'] = $anchor;
            }
            // Moved occurrences can cross a segment boundary. Preserve the ones that have already happened.
            foreach ($slot['exceptions'] as $date=>$override) {
                $exception = self::exception($override);
                if ($date >= $original && ($exception['start'] ?? self::scheduledAt($slot,$date)) >= $now) {
                    $slot['exceptions'][$date] = ['skip'=>true]+$exception;
                }
            }
            $agenda[$id] = $slot;
        }
    }

    private static function fields(array $input): array
    {
        $fields = [];
        if (isset($input['title'])) {
            $fields['title'] = Workspace::text($input['title'],180);
        }
        if (isset($input['description'])) {
            $fields['description'] = $input['description'] === '' ? '' : Workspace::text($input['description'],4000);
        }
        if (isset($input['color'])) {
            if (!preg_match('/^#[a-f0-9]{6}$/iD',$input['color'])) {
                throw new DomainException('Couleur attendue au format #RRGGBB.');
            }
            $fields['color'] = strtolower($input['color']);
        }
        if (array_key_exists('duration_minutes',$input)) {
            $duration = $input['duration_minutes'];
            if (!is_int($duration) || $duration < 1 || $duration > self::MAX_DURATION_MINUTES) {
                throw new DomainException('La durée doit être un nombre entier compris entre 1 et 525 600 minutes.');
            }
            $fields['duration_minutes'] = $duration;
        }
        return $fields;
    }

    private static function assertFuture(string $start, string $now): void
    {
        if ($start < $now) {
            throw new DomainException('Les créneaux passés sont en lecture seule.');
        }
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int)(new DateTimeImmutable(substr($from,0,10)))->diff(new DateTimeImmutable(substr($to,0,10)))->format('%r%a');
    }

    private static function shiftDays(string $time, int $days): string
    {
        return (new DateTimeImmutable(substr($time,0,10)))->modify(sprintf('%+d days',$days))->format('Y-m-d').substr($time,10);
    }

    private static function scheduledAt(array $slot, string $original): string
    {
        return self::shiftDays($slot['start'],self::daysBetween($slot['anchor'] ?? $slot['start'],$original));
    }

    private static function firstUnelapsedOriginal(array $slot, string $original, string $now): string
    {
        $scheduled = self::scheduledAt($slot,$original);
        $step = $slot['repeat'] === 'weekly' ? 7 : 1;
        $elapsed = max(0,self::daysBetween($scheduled,$now));
        $offset = intdiv($elapsed,$step)*$step;
        if (self::shiftDays($scheduled,$offset) < $now) {
            $offset += $step;
        }
        return self::shiftDays($original,$offset);
    }

    private static function isOccurrence(array $slot, string $original): bool
    {
        $anchor = $slot['anchor'] ?? $slot['start'];
        if ($original < $anchor || (isset($slot['until']) && $original >= $slot['until']) || substr($original,11) !== substr($anchor,11)) {
            return false;
        }
        return match ($slot['repeat']) {
            'daily' => true,
            'weekly' => self::daysBetween($anchor,$original) % 7 === 0,
            default => $original === $anchor,
        };
    }

    private static function exception(array|string $value): array
    {
        return is_string($value) ? ['start'=>$value] : $value;
    }

    private static function occurrenceException(array $slot, string $original): array
    {
        $exception = self::exception($slot['exceptions'][$original] ?? []);
        if (!empty($exception['skip']) || (!$exception && !self::isOccurrence($slot,$original))) {
            throw new DomainException('Occurrence inconnue.');
        }
        return $exception;
    }

    private static function occurrence(string $id, array $slot, string $original, string $start, array $override): array
    {
        $row = array_replace([
            'id'=>$id,'original'=>$original,'repeat'=>$slot['repeat'],'start'=>$start,'title'=>$slot['title'],
            'description'=>$slot['description'] ?? '', 'color'=>$slot['color'] ?? self::DEFAULT_COLOR,
            'duration_minutes'=>$slot['duration_minutes'] ?? null,
        ],$override);
        $row['end'] = null;
        if ($row['duration_minutes'] !== null) {
            $start = new DateTimeImmutable($row['start']);
            $row['start_at'] = $start->format('Y-m-d\TH:iP');
            $row['end'] = $start->setTimestamp($start->getTimestamp()+60*$row['duration_minutes'])->format('Y-m-d\TH:iP');
        }
        return $row;
    }

    public static function week(array $agenda, string $start): array
    {
        $day = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $start)
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $start) : false;
        if (!$day || $day->format('Y-m-d') !== $start) {
            throw new DomainException('Date de début attendue au format AAAA-MM-JJ.');
        }
        return self::upcoming($agenda,$day,7,includeOverlaps:true);
    }

    public static function upcoming(array $agenda, ?DateTimeImmutable $day = null, int $days = 14, bool $includeOverlaps = false): array
    {
        $day = ($day ?? new DateTimeImmutable('today'))->setTime(0,0);
        $end = $day->modify('+'.$days.' days');
        $dayKey = $day->format('Y-m-d');
        $endKey = $end->format('Y-m-d');
        $rows = [];
        foreach (Workspace::active($agenda) as $id=>$slot) {
            $anchor = $slot['anchor'] ?? $slot['start'];
            $shift = self::daysBetween($slot['start'],$anchor);
            $duration = $includeOverlaps ? ($slot['duration_minutes'] ?? 0) : 0;
            $from = $day->setTimestamp($day->getTimestamp()-60*$duration)->setTime(0,0);
            $first = new DateTimeImmutable(substr($slot['start'],0,10),$day->getTimezone());
            for ($date=max($from,$first); $date < $end; $date=$date->modify('+1 day')) {
                $occurrence = $date->format('Y-m-d').substr($slot['start'],10);
                $original = self::shiftDays($date->format('Y-m-d').substr($anchor,10),$shift);
                if (isset($slot['exceptions'][$original]) || !self::isOccurrence($slot,$original)) {
                    continue;
                }
                $row = self::occurrence((string)$id,$slot,$original,$occurrence,[]);
                if ($date >= $day || self::endsAfter($row,$day)) {
                    $rows[] = $row;
                }
            }
            foreach ($slot['exceptions'] as $original=>$replacement) {
                $override = self::exception($replacement);
                $start = $override['start'] ?? self::scheduledAt($slot,$original);
                if (!empty($override['skip']) || $start >= $endKey || (!$includeOverlaps && $start < $dayKey)) {
                    continue;
                }
                $row = self::occurrence((string)$id,$slot,$original,$start,$override);
                if ($start >= $dayKey || self::endsAfter($row,$day)) {
                    $rows[] = $row;
                }
            }
        }
        usort($rows,static fn($a,$b)=>strcmp($a['start'],$b['start']));
        return $rows;
    }

    private static function endsAfter(array $row, DateTimeImmutable $day): bool
    {
        return $row['end'] !== null && new DateTimeImmutable($row['end']) > $day;
    }

    public static function withProposals(array $state): array
    {
        $rows = self::upcoming($state['agenda']);
        foreach ($rows as &$slot) {
            $definition = $state['agenda'][$slot['id']];
            $series = $definition['series'] ?? $slot['id'];
            $project = $definition['project'] ?? null;
            $slot['project'] = isset($state['projects'][$project]['deleted_at']) ? null : $project;
            $slot['proposal'] = self::proposal($state,$series,$slot['start']);
        }
        return $rows;
    }

    public static function proposal(array $state, string $series, string $start): ?array
    {
        $proposal = $state['proposals'][$series][$start] ?? null;
        return isset($state['rooms'][$proposal['room'] ?? '']['deleted_at']) ? null : $proposal;
    }
}
