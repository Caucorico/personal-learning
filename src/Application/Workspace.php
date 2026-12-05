<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class Workspace
{
    public static function initial(): array
    {
        return [
            'version'=>1, 'profile'=>[], 'settings'=>['default'=>'local', 'cap'=>0, 'period'=>'month'],
            'agents'=>['master'=>['name'=>'Master','role'=>'Coordonner les projets de l’utilisateur.','model'=>'local']],
            'rooms'=>['general'=>['name'=>'Général','agent'=>'master','project'=>null]],
            'projects'=>['electronique'=>['title'=>'Électronique · Advent of Code','goal'=>'Construire un circuit dédié à Advent of Code.','curriculum'=>'source','notes'=>'']],
            'sessions'=>[], 'messages'=>[], 'missions'=>[], 'agenda'=>[], 'jobs'=>[], 'events'=>[], 'usage'=>[],
            'contexts'=>[], 'lastWake'=>null, 'telegramOffset'=>0, 'outbox'=>[],
        ];
    }

    public static function id(): string
    {
        return bin2hex(random_bytes(8));
    }

    public static function event(array &$s, string $kind, string $text, string $agent = 'master', ?string $mission = null): void
    {
        $s['events'][] = ['at'=>date(DATE_ATOM),'kind'=>$kind,'text'=>$text,'agent'=>$agent,'mission'=>$mission];
    }

    public static function queue(array &$s, string $agent, string $kind, string $text, ?string $room = null, ?string $mission = null): string
    {
        self::item($s['agents'], $agent);
        $id = self::id();
        $s['jobs'][$id] = compact('agent','kind','text','room','mission') + ['status'=>'queued','at'=>date(DATE_ATOM)];
        return $id;
    }

    public static function wake(array &$s, int $timestamp): void
    {
        $slot = intdiv($timestamp, 300);
        if ($slot <= ($s['lastWake'] ?? -1)) {
            return;
        }
        $s['lastWake'] = $slot;
        foreach ($s['jobs'] as $job) {
            if ($job['kind'] === 'wake' && in_array($job['status'], ['queued','running'], true)) {
                return;
            }
        }
        self::queue($s, 'master', 'wake', 'Réveil périodique.');
    }

    public static function message(array &$s, string $room, string $author, string $text, bool $telegram = false): string
    {
        $r = self::item($s['rooms'], $room);
        $text = self::text($text, 24000);
        $id = self::id();
        $s['messages'][$id] = compact('room','author','text') + ['at'=>date(DATE_ATOM)];
        if ($author === 'user') {
            $job = self::queue($s, $r['agent'], 'user', $text, $room, $r['mission'] ?? null);
            $s['jobs'][$job]['origin'] = $telegram ? 'telegram' : 'web';
        } else {
            self::event($s, 'publication', 'Message publié dans '.$r['name'], $author, $r['mission'] ?? null);
            if ($telegram) {
                for ($offset=0; $offset<mb_strlen($text); $offset+=4000) {
                    $s['outbox'][$id.'-'.$offset] = ['status'=>'queued','text'=>mb_substr($text,$offset,4000),'room'=>$room];
                }
            }
        }
        return $id;
    }

    public static function agent(array &$s, string $name, string $role): string
    {
        $id = self::id();
        $s['agents'][$id] = ['name'=>self::text($name,80),'role'=>self::text($role,2000),'model'=>$s['settings']['default']];
        self::event($s, 'agent', 'Assistant créé · '.$name, $id);
        return $id;
    }

    public static function progress(array $sessions): array
    {
        $projects = [];
        foreach ($sessions as $session) {
            $project = $session['project'];
            $projects[$project] ??= ['sessions'=>0,'lessons'=>[]];
            ++$projects[$project]['sessions'];
            $projects[$project]['latest'] = $session;
            if (isset($session['lesson'])) {
                $lesson = $session['lesson'];
                $previous = $projects[$project]['lessons'][$lesson] ?? 'en_cours';
                $projects[$project]['lessons'][$lesson] = $session['status'] ?? $previous;
            }
        }
        return $projects;
    }

    public static function text(mixed $value, int $max = 8000): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $max) {
            throw new DomainException("Texte vide ou trop long (maximum $max octets).");
        }
        return trim($value);
    }

    public static function item(array $items, string $id): array
    {
        return $items[$id] ?? throw new DomainException('Référence inconnue.');
    }
}
