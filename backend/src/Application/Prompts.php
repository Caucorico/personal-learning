<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class Prompts
{
    private const PAGE_SIZE = 8;
    private const MAX_LENGTH = 100000;
    private const SITUATIONS = [
        'chat'=>'Chat',
        'wake'=>'Réveil',
        'telegram'=>'Telegram',
        'private_thread'=>'Fil privé Master et tuteur',
        'flashcard'=>'Discussion sous une carte de révision',
        'mission'=>'Mission confiée',
        'mission_message'=>'Échange de mission',
        'mission_result'=>'Bilan de mission',
    ];

    public static function restore(array &$state): void
    {
        $missing = array_diff_key($state['agents'], $state['assistant_prompts'] ?? []);
        if (!$missing) {
            return;
        }
        // Expand shared versions for existing assistants once. New assistants start with their own defaults.
        $source = isset($state['assistant_prompts']) ? LegacyPrompts::original() : ($state['prompts'] ?? LegacyPrompts::original());
        $state['assistant_prompts'] ??= [];
        foreach ($missing as $agent=>$assistant) {
            foreach (self::situations((string) $agent, $assistant) as $situation=>$_) {
                $versions = array_map(static fn(array $version) => [
                    'id'=>$version['id'],
                    'at'=>$version['at'],
                    'text'=>LegacyPrompts::text($version, (string) $agent, $assistant, $situation),
                ], $source['versions']);
                $state['assistant_prompts'][$agent][$situation] = ['active_id'=>$source['active_id'],'versions'=>$versions];
            }
        }
    }

    public static function situation(array $job): string
    {
        return match (true) {
            isset($job['flashcard_id']) => 'flashcard',
            ($job['origin'] ?? null) === 'telegram' => 'telegram',
            isset($job['tutor_room']) => 'private_thread',
            $job['kind'] === 'wake' && $job['agent'] === 'master' => 'wake',
            $job['kind'] === 'user' => 'chat',
            $job['kind'] === 'submit_result' => 'mission_result',
            $job['kind'] === 'message_agent' || $job['agent'] === 'master' => 'mission_message',
            default => 'mission',
        };
    }

    public static function agents(array $state, mixed $page): array
    {
        $agents = [];
        foreach (Workspace::active($state['agents']) as $id=>$row) {
            $agents[] = ['id'=>(string) $id,'name'=>$row['name'],'model'=>$row['model'],'mission_agent'=>!empty($row['mission_agent'])];
        }
        return self::paginate($agents, $page);
    }

    public static function index(array $state, string $agent, ?string $situation, mixed $page): array
    {
        $assistant = Workspace::activeItem($state['agents'], $agent);
        $situations = self::situations($agent, $assistant);
        $situation ??= array_key_first($situations);
        $history = self::history($state, $agent, $situation);
        $versions = array_map(static fn(array $version) => ['id'=>$version['id'],'at'=>$version['at']],
            array_reverse($history['versions']));
        return [
            'assistant'=>['id'=>$agent,'name'=>$assistant['name'],'model'=>$assistant['model']],
            'situations'=>$situations,
            'situation'=>$situation,
            'active_id'=>$history['active_id'],
        ] + self::paginate($versions, $page);
    }

    public static function version(array $state, string $agent, string $situation, int $id): array
    {
        Workspace::activeItem($state['agents'], $agent);
        return self::history($state, $agent, $situation)['versions'][$id]
            ?? throw new DomainException('Version de prompt inconnue.');
    }

    public static function active(array $state, string $agent, string $situation): array
    {
        $history = self::history($state, $agent, $situation);
        return $history['versions'][$history['active_id']];
    }

    public static function save(array &$state, string $agent, string $situation, mixed $value): int
    {
        Workspace::activeItem($state['agents'], $agent);
        if (!is_string($value) || mb_strlen($value) > self::MAX_LENGTH) {
            throw new DomainException('Le prompt doit contenir au maximum 100 000 caractères.');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $value);
        $history = self::history($state, $agent, $situation);
        $active = $history['versions'][$history['active_id']];
        if ($active['text'] === $text) {
            return $active['id'];
        }

        $id = array_key_last($history['versions']) + 1;
        $history['versions'][$id] = ['id'=>$id,'at'=>date(DATE_ATOM),'text'=>$text];
        $history['active_id'] = $id;
        $state['assistant_prompts'][$agent][$situation] = $history;
        Workspace::event($state, 'réglage', 'Prompt enregistré et activé · '.self::SITUATIONS[$situation].' · version '.$id, $agent);
        return $id;
    }

    public static function activate(array &$state, string $agent, string $situation, mixed $id): int
    {
        if (!is_int($id)) {
            throw new DomainException('Version de prompt inconnue.');
        }
        self::version($state, $agent, $situation, $id);
        if ($state['assistant_prompts'][$agent][$situation]['active_id'] !== $id) {
            $state['assistant_prompts'][$agent][$situation]['active_id'] = $id;
            Workspace::event($state, 'réglage', 'Prompt activé · '.self::SITUATIONS[$situation].' · version '.$id, $agent);
        }
        return $id;
    }

    private static function situations(string $agent, array $assistant): array
    {
        if (!empty($assistant['mission_agent'])) {
            return array_intersect_key(self::SITUATIONS, ['mission'=>true,'mission_message'=>true]);
        }
        return array_diff_key(self::SITUATIONS, $agent === 'master'
            ? ['mission'=>true]
            : ['wake'=>true,'telegram'=>true,'mission_result'=>true]);
    }

    private static function history(array $state, string $agent, string $situation): array
    {
        return $state['assistant_prompts'][$agent][$situation]
            ?? throw new DomainException('Situation indisponible pour cet assistant.');
    }

    private static function paginate(array $items, mixed $requestedPage): array
    {
        $page = filter_var($requestedPage, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1) {
            throw new DomainException('Page de prompts invalide.');
        }
        $total = count($items);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($page, $pages);
        return [
            'page'=>$page,
            'pages'=>$pages,
            'total'=>$total,
            'items'=>array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
        ];
    }
}
