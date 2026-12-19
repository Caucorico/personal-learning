<?php
declare(strict_types=1);

namespace Atelier\Application;

final class Decisions
{
    private const READ_TOOLS = ['get_context','get_usage','get_schedule','list_rooms','get_room_history','get_telegram_history','get_project','get_lesson','get_progress',
        'search_memory','search_web','read_work','list_deleted_projects','list_deleted_rooms','list_deleted_agents','get_tutor_thread','list_tasks',
        'get_flashcard_stats','list_at_risk_flashcards','list_ai_reviews_today'];

    private const LABELS = [
        'get_context'=>'Consulter le contexte', 'get_usage'=>'Consulter le budget',
        'get_schedule'=>'Consulter l’agenda', 'list_rooms'=>'Lister les salons',
        'get_room_history'=>'Lire l’historique du salon', 'get_telegram_history'=>'Lire l’historique Telegram',
        'get_project'=>'Consulter un projet', 'get_lesson'=>'Lire une leçon',
        'get_progress'=>'Consulter la progression', 'search_memory'=>'Chercher dans la mémoire', 'search_web'=>'Rechercher sur le Web',
        'read_work'=>'Lire un document', 'save_work'=>'Enregistrer un document',
        'post_to_room'=>'Envoyer un message dans un salon', 'send_message'=>'Envoyer un message sur Telegram',
        'reply_room'=>'Répondre dans un salon', 'reply_telegram'=>'Répondre sur Telegram', 'reply_flashcard'=>'Répondre sur une carte',
        'message_agent'=>'Écrire dans le fil de la mission', 'submit_result'=>'Remettre un bilan',
        'message_master'=>'Écrire au Master en privé', 'message_tutor'=>'Écrire au tuteur en privé',
        'get_tutor_thread'=>'Lire le fil privé du tuteur',
        'record_session'=>'Enregistrer une séance', 'create_agent'=>'Créer un assistant', 'delete_agent'=>'Supprimer un assistant',
        'delete_room'=>'Supprimer un salon', 'delete_project'=>'Supprimer un projet',
        'list_deleted_agents'=>'Lister les assistants supprimés', 'list_deleted_rooms'=>'Lister les salons supprimés',
        'list_deleted_projects'=>'Lister les projets supprimés',
        'delegate_task'=>'Déléguer une mission', 'set_preference'=>'Mémoriser une préférence',
        'save_project'=>'Enregistrer un projet', 'save_lesson'=>'Enregistrer une leçon',
        'list_tasks'=>'Lister les tâches', 'save_task'=>'Enregistrer une tâche', 'delete_task'=>'Supprimer une tâche',
        'set_slot'=>'Planifier un créneau', 'postpone_slot'=>'Reporter un créneau', 'edit_slot'=>'Modifier un créneau',
        'delete_slot'=>'Supprimer un créneau',
        'create_flashcard'=>'Créer une carte de révision', 'update_flashcard'=>'Modifier une carte de révision',
        'delete_flashcard'=>'Supprimer une carte de révision', 'get_flashcard_stats'=>'Consulter les résultats de révision',
        'save_flashcard_chain'=>'Enregistrer une chaîne de cartes', 'delete_flashcard_chain'=>'Dissoudre une chaîne de cartes',
        'list_at_risk_flashcards'=>'Lister les cartes à risque d’oubli',
        'add_flashcard_to_today'=>'Ajouter une carte à Révision IA', 'list_ai_reviews_today'=>'Consulter la sélection IA du jour',
        'no_action'=>'Ne rien faire', 'finish'=>'Terminer après une demande d’action',
        'output_limit'=>'Limite de sortie atteinte',
        'multiple'=>'Plusieurs décisions au même tour', 'unknown'=>'Décision non identifiée',
    ];

    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? 'Utiliser l’outil '.$type;
    }

    public static function category(array $items): string
    {
        return count($items) > 1 ? 'multiple' : ($items[0]['type'] ?? 'unknown');
    }

    public static function isAction(string $type): bool
    {
        return !in_array($type,self::READ_TOOLS,true) && !in_array($type,['no_action','finish'],true);
    }

    public static function byCall(array $s): array
    {
        $tools = $traced = [];
        foreach ($s['events'] as $index=>$event) {
            $details = $event['details'] ?? [];
            if ($event['kind'] === 'ia' && !empty($details['model_trace']) && isset($details['model_call'])) {
                $traced[$details['model_call']] = true;
            }
            if (isset($details['model_call'],$details['tool'])) {
                $tools[$details['model_call']][$details['call_id'] ?? $index] = [
                    'type'=>$details['tool'],'call_id'=>$details['call_id'] ?? null,'tool_event'=>$index+1,
                ];
            }
        }
        $lastCalls = [];
        foreach ($s['usage'] as $id=>$usage) {
            $lastCalls[$usage['job']] = $id;
        }
        $replies = self::historicalReplies($s,$lastCalls);
        $decisions = $acted = [];
        foreach ($s['usage'] as $id=>$usage) {
            $jobId = $usage['job'];
            $job = $s['jobs'][$jobId] ?? [];
            $toolCalls = $tools[$id] ?? [];
            $items = $usage['decisions'] ?? array_values($toolCalls);
            if (!$items && isset($replies[$id])) {
                $items = [$replies[$id]];
            }
            // Legacy background executions could only end by returning a turn without tools.
            if (!$items && isset($traced[$id]) && $lastCalls[$jobId] === $id && ($job['status'] ?? null) === 'done'
                && ($job['kind'] ?? 'user') !== 'user' && !isset($usage['error'])) {
                $items = [['type'=>isset($acted[$jobId]) ? 'finish' : 'no_action']];
            }
            foreach ($items as &$item) {
                $item += $toolCalls[$item['call_id'] ?? ''] ?? [];
                if (!isset($item['call_id']) && array_key_exists('room_id',$item)) {
                    $item['type'] = match ($item['type']) {
                        'post_to_room'=>'reply_room',
                        'send_message'=>'reply_telegram',
                        default=>$item['type'],
                    };
                }
                if (self::isAction($item['type'])) {
                    $acted[$jobId] = true;
                }
            }
            unset($item);
            if ($items) {
                $decisions[$id] = $items;
            }
        }
        return $decisions;
    }

    private static function historicalReplies(array $s, array $lastCalls): array
    {
        $candidates = [];
        foreach ($lastCalls as $jobId=>$call) {
            $job = $s['jobs'][$jobId] ?? [];
            $usage = $s['usage'][$call];
            if (($job['kind'] ?? null) !== 'user' || $job['status'] !== 'done' || isset($usage['decisions']) || isset($usage['error'])) {
                continue;
            }
            $onTelegram = ($job['origin'] ?? null) === 'telegram';
            if ($onTelegram || $job['room'] !== null) {
                $candidates[$call] = ['job'=>(string) $jobId,'agent'=>$job['agent'],'room_id'=>$onTelegram ? null : $job['room'],
                    'mission'=>$job['mission'] ?? null,
                    'type'=>$onTelegram ? 'reply_telegram' : 'reply_room'];
            }
        }
        if (!$candidates) {
            return [];
        }

        $activeCall = null;
        $publications = [];
        foreach ($s['events'] as $index=>$event) {
            if ($event['kind'] === 'ia') {
                $call = $event['details']['model_call'] ?? '';
                $activeCall = isset($candidates[$call]) ? $call : null;
                continue;
            }
            if ($activeCall === null) {
                continue;
            }
            $candidate = $candidates[$activeCall];
            if ($event['kind'] === 'fin' && (string) ($event['details']['job'] ?? '') === $candidate['job']) {
                $activeCall = null;
                continue;
            }
            $onTelegram = $candidate['type'] === 'reply_telegram';
            $isPublication = $onTelegram
                ? $event['kind'] === 'telegram' && $event['text'] === 'Message en attente d’envoi sur Telegram.'
                : $event['kind'] === 'publication' && ($event['mission'] ?? null) === $candidate['mission'];
            if (!$isPublication || $event['agent'] !== $candidate['agent']) {
                continue;
            }
            // A publication by an explicit tool is followed by its trace in the same store transaction.
            $next = $s['events'][$index+1] ?? [];
            $tool = $onTelegram ? 'send_message' : 'post_to_room';
            if (($next['details']['tool'] ?? null) === $tool && ($next['agent'] ?? null) === $candidate['agent']
                && in_array($next['kind'],['outil','mcp'],true)) {
                continue;
            }
            $publications[$activeCall] = array_key_exists($activeCall,$publications) ? null : $event['at'];
        }

        if (!$publications) {
            return [];
        }
        $messages = [];
        foreach ($s['messages'] as $id=>$message) {
            if ($message['author'] === 'user') {
                continue;
            }
            $key = self::replyKey($message['author'],$message['room'],$message['at']);
            $messages[$key][] = $id;
        }
        $replies = [];
        foreach ($publications as $call=>$at) {
            if ($at === null) {
                continue;
            }
            $candidate = $candidates[$call];
            $key = self::replyKey($candidate['agent'],$candidate['room_id'],$at);
            // The message is written immediately before the publication event.
            $previous = (new \DateTimeImmutable($at))->modify('-1 second')->format(DATE_ATOM);
            $previousKey = self::replyKey($candidate['agent'],$candidate['room_id'],$previous);
            $matches = array_merge($messages[$key] ?? [],$messages[$previousKey] ?? []);
            $replies[$call] = ['type'=>$candidate['type'],'room_id'=>$candidate['room_id'],
                'message_id'=>count($matches) === 1 ? $matches[0] : null];
        }
        return $replies;
    }

    private static function replyKey(string $agent, ?string $room, string $at): string
    {
        return $agent.'|'.$room.'|'.$at;
    }

    public static function describe(array $s, array $decision, bool $includeArguments = false): array
    {
        $type = $decision['type'];
        $label = self::label($type);
        $arguments = null;
        if (isset($decision['tool_event']) && ($includeArguments || in_array($type,['post_to_room','delegate_task'],true))) {
            $arguments = json_decode($s['toolTraces'][$decision['tool_event']]['arguments'] ?? 'null');
        } elseif ($includeArguments && isset($s['messages'][$decision['message_id'] ?? ''])) {
            $message = $s['messages'][$decision['message_id']];
            $arguments = (object)array_filter(['channel'=>$message['channel'],'room_id'=>$message['room'],'text'=>$message['text']],
                static fn($value)=>$value !== null);
        } elseif ($includeArguments && isset($decision['flashcard_id'],$decision['comment_id'])) {
            $id = $decision['flashcard_id'];
            $reply = $s['flashcard_threads'][$id][$decision['comment_id']]['reply'];
            $arguments = (object) ['flashcard_id'=>$id,'text'=>$reply['text']];
        }
        if ($type === 'post_to_room' || $type === 'reply_room') {
            $room = $arguments->room_id ?? $decision['room_id'] ?? null;
            if (is_string($room)) {
                $label = ($type === 'reply_room' ? 'Répondre dans le salon ' : 'Envoyer un message dans le salon ')
                    .($s['rooms'][$room]['name'] ?? $room);
            }
        } elseif ($type === 'delegate_task' && is_string($arguments->agent_id ?? null)) {
            $agent = $arguments->agent_id;
            $label = 'Déléguer une mission à '.($s['agents'][$agent]['name'] ?? $agent);
        }
        if (!$includeArguments) {
            return compact('type','label');
        }
        $toolEvent = isset($decision['tool_event']) ? $s['events'][$decision['tool_event']-1] : [];
        return compact('type','label','arguments') + ['error'=>$toolEvent['details']['error'] ?? null];
    }
}
