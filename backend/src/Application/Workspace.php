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
            'tasks'=>[], 'sessions'=>[], 'flashcards'=>[], 'flashcard_chains'=>[], 'flashcard_threads'=>[], 'messages'=>[], 'missions'=>[], 'tutor_threads'=>[], 'agenda'=>[], 'jobs'=>[], 'events'=>[], 'usage'=>[],
            'contexts'=>[], 'room_contexts'=>[], 'lastWake'=>null, 'telegramOffset'=>0, 'outbox'=>[],
        ];
    }

    public static function id(): string
    {
        return bin2hex(random_bytes(8));
    }

    public static function event(array &$s, string $kind, string $text, string $agent = 'master', ?string $mission = null, array $details = []): void
    {
        $event = ['at'=>date(DATE_ATOM),'kind'=>$kind,'text'=>$text,'agent'=>$agent,'mission'=>$mission];
        if ($details) {
            $event['details'] = $details;
        }
        $s['events'][] = $event;
    }

    public static function queue(array &$s, string $agent, string $kind, string $text, ?string $room = null, ?string $mission = null): string
    {
        self::activeItem($s['agents'], $agent);
        $id = 'job_'.self::id();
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

    /** A null room routes the conversation through Telegram. */
    public static function message(array &$s, ?string $room, string $author, string $text): string
    {
        $r = $room === null ? null : self::activeItem($s['rooms'], $room);
        $channel = $room === null ? 'telegram' : 'web';
        $text = self::text($text, 24000);
        $id = self::id();
        $s['messages'][$id] = compact('channel','room','author','text') + ['at'=>date(DATE_ATOM)];
        if ($author === 'user') {
            $job = self::queue($s, $r['agent'] ?? 'master', 'user', $text, $room, $r['mission'] ?? null);
            $s['jobs'][$job]['origin'] = $channel;
            $s['jobs'][$job]['message_id'] = $id;
        } elseif ($room === null) {
            self::event($s, 'telegram', 'Message en attente d’envoi sur Telegram.', $author);
            for ($offset=0; $offset<mb_strlen($text); $offset+=4000) {
                $s['outbox'][$id.'-'.$offset] = ['status'=>'queued','text'=>mb_substr($text,$offset,4000)];
            }
        } else {
            self::event($s, 'publication', 'Message publié dans '.$r['name'], $author, $r['mission'] ?? null);
        }
        return $id;
    }

    public static function roomMessages(array $s, string $room): array
    {
        return array_filter($s['messages'], static fn(array $message): bool =>
            $message['channel'] === 'web' && $message['room'] === $room);
    }

    public static function telegramMessages(array $s): array
    {
        return array_filter($s['messages'], static fn(array $message): bool => $message['channel'] === 'telegram');
    }

    public static function restoreMessageChannels(array &$s): void
    {
        $last = array_key_last($s['messages']);
        if ($last === null || isset($s['messages'][$last]['channel'])) {
            return;
        }
        // Earlier versions wrote each incoming message and its job together, in insertion order.
        // Include web jobs too so identical texts sent on both channels keep their own origin.
        $jobs = [];
        foreach (array_reverse($s['jobs'], true) as $jobId=>$job) {
            if ($job['kind'] === 'user' && !isset($job['message_id'])) {
                $jobs[$job['room']][$job['text']][] = $jobId;
            }
        }
        foreach ($s['messages'] as $id=>&$message) {
            if (isset($message['channel'])) {
                continue;
            }
            $telegram = !empty($message['telegram_only']) || isset($s['outbox'][$id.'-0']);
            if ($message['author'] === 'user' && !empty($jobs[$message['room']][$message['text']])) {
                $jobId = array_pop($jobs[$message['room']][$message['text']]);
                $s['jobs'][$jobId]['message_id'] = $id;
                $telegram = ($s['jobs'][$jobId]['origin'] ?? 'web') === 'telegram';
                if ($telegram) {
                    $s['jobs'][$jobId]['room'] = null;
                }
            }
            $message['channel'] = $telegram ? 'telegram' : 'web';
            if ($telegram) {
                $message['room'] = null;
                unset($message['telegram_only']);
                $slot = $message['slot_id'] ?? null;
                $at = $message['occurrence'] ?? null;
                if ($slot !== null && ($s['proposals'][$slot][$at]['message'] ?? null) === $id) {
                    unset($s['proposals'][$slot][$at]['room']);
                    $s['proposals'][$slot][$at]['channel'] = 'telegram';
                }
            }
        }
    }

    public static function agent(array &$s, string $name, string $role): string
    {
        $id = self::id();
        $s['agents'][$id] = ['name'=>self::text($name,80),'role'=>self::text($role,2000),'model'=>$s['settings']['default']];
        self::event($s, 'agent', 'Assistant créé · '.$name, $id);
        return $id;
    }

    public static function assistants(array $s): array
    {
        return array_filter(self::active($s['agents']), static fn(array $agent): bool => empty($agent['mission_agent']));
    }

    public static function missionAgent(array &$s, string $model, string $name): string
    {
        $id = 'mission-agent-'.substr(hash('sha256', $model), 0, 24);
        $s['agents'][$id] ??= ['name'=>$name,'model'=>$model,'mission_agent'=>true,
            'role'=>'Exécute le travail ponctuel confié par le Master et transmets-lui le résultat.'];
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

    public static function active(array $items): array
    {
        return array_filter($items,static fn($item)=>!isset($item['deleted_at']));
    }

    public static function activeItem(array $items, string $id): array
    {
        $item = self::item($items,$id);
        if (isset($item['deleted_at'])) {
            throw new DomainException('Référence inconnue.');
        }
        return $item;
    }

    public static function delete(array &$s, string $kind, string $id): array
    {
        if ($kind === 'agents' && $id === 'master') {
            throw new DomainException('Le Master est l’assistant système de l’atelier.');
        }
        if ($kind === 'agents' && !empty($s['agents'][$id]['mission_agent'])) {
            throw new DomainException('Cet agent est réservé au système de l’atelier.');
        }
        if ($kind === 'rooms' && $id === 'general') {
            throw new DomainException('Le salon Général est réservé au Master.');
        }
        $item = self::item($s[$kind],$id);
        if (isset($item['deleted_at'])) {
            return ['id'=>$id,'deleted_at'=>$item['deleted_at']];
        }
        $at = date(DATE_ATOM);
        $s[$kind][$id]['deleted_at'] = $at;
        if ($kind === 'projects') {
            foreach ($s['tasks'] ?? [] as $taskId=>$task) {
                if ($task['project'] === $id && !isset($task['deleted_at'])) {
                    $s['tasks'][$taskId]['project'] = null;
                }
            }
        }
        if ($kind !== 'rooms') {
            $relation = $kind === 'agents' ? 'agent' : 'project';
            foreach ($s['rooms'] as $roomId=>$room) {
                if ($roomId !== 'general' && ($room[$relation] ?? null) === $id && !isset($room['deleted_at'])) {
                    $s['rooms'][$roomId]['deleted_at'] = $at;
                }
            }
        }
        foreach ($s['jobs'] as $jobId=>$job) {
            if ($job['status'] === 'queued' && !self::jobIsActive($s,$job) && !FlashcardDiscussion::redirect($s,$jobId,$job)) {
                $s['jobs'][$jobId]['status'] = 'cancelled';
            }
        }
        return ['id'=>$id,'deleted_at'=>$at];
    }

    public static function deleted(array $items): array
    {
        $deleted = [];
        foreach ($items as $id=>$item) {
            if (isset($item['deleted_at'])) {
                $deleted[] = ['id'=>(string)$id] + array_intersect_key($item,array_flip(['name','title','deleted_at']));
            }
        }
        usort($deleted,static fn($a,$b)=>strtotime($b['deleted_at']) <=> strtotime($a['deleted_at']));
        return $deleted;
    }

    public static function activeMissions(array $s): array
    {
        return array_filter($s['missions'], static fn($mission) =>
            !isset($s['rooms'][$mission['room'] ?? '']['deleted_at'])
            && !isset($s['projects'][$mission['project'] ?? '']['deleted_at']));
    }

    public static function jobIsActive(array $s, array $job): bool
    {
        $mission = $s['missions'][$job['mission'] ?? ''] ?? [];
        $cardProject = $s['flashcards'][$job['flashcard_id'] ?? '']['project'] ?? '';
        return !isset($s['agents'][$job['agent']]['deleted_at'])
            && !isset($s['rooms'][$job['room'] ?? '']['deleted_at'])
            && !isset($s['rooms'][$job['tutor_room'] ?? '']['deleted_at'])
            && !isset($s['rooms'][$mission['room'] ?? '']['deleted_at'])
            && !isset($s['projects'][$mission['project'] ?? '']['deleted_at'])
            && !isset($s['projects'][$cardProject]['deleted_at']);
    }

    public static function projectRows(array $s, string $kind): array
    {
        return array_filter($s[$kind] ?? [],static fn($row)=>!isset($s['projects'][$row['project'] ?? '']['deleted_at']));
    }

    public static function work(array $s, string $id): array
    {
        $work = self::item($s['works'] ?? [],$id);
        if (isset($s['projects'][$work['project'] ?? '']['deleted_at'])) {
            throw new DomainException('Référence inconnue.');
        }
        return $work;
    }
}
