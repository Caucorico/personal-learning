<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class FlashcardDiscussion
{
    public static function send(array &$s, array $arguments): string
    {
        $id = Workspace::text($arguments['id'] ?? null, 64);
        $card = self::card($s, $id);
        $text = Workspace::text($arguments['text'] ?? null, 4000);
        $request = Workspace::text($arguments['request_id'] ?? Workspace::id(), 80);
        $message = 'comment-'.$request;
        if (isset($s['flashcard_threads'][$id][$message])) {
            if ($s['flashcard_threads'][$id][$message]['text'] !== $text) {
                throw new DomainException('Cet identifiant correspond déjà à un autre commentaire.');
            }
            return $message;
        }
        if (isset($card['deleted_at'])) {
            throw new DomainException('Cette carte a été supprimée.');
        }

        $agent = self::recipient($s, $card);
        $job = Workspace::queue($s, $agent, 'user', $text);
        $s['jobs'][$job] += ['origin'=>'flashcard', 'flashcard_id'=>$id, 'message_id'=>$message];
        $s['flashcard_threads'][$id][$message] = compact('text', 'job') + ['at'=>date(DATE_ATOM)];
        Workspace::event($s, 'commentaire', 'Commentaire sur une carte', $agent, details:['job'=>$job, 'flashcard_id'=>$id]);
        return $message;
    }

    public static function read(array $s, string $id): array
    {
        $card = self::card($s, $id);
        $recipient = self::recipient($s, $card);
        $messages = [];
        foreach ($s['flashcard_threads'][$id] ?? [] as $messageId=>$comment) {
            $job = $s['jobs'][$comment['job']];
            $messages[] = ['id'=>$messageId, 'author'=>'user', 'text'=>$comment['text'], 'at'=>$comment['at'],
                'status'=>isset($comment['reply']) ? null : $job['status']] + array_intersect_key($job,['response_error'=>true]);
            if (isset($comment['reply'])) {
                $messages[] = ['id'=>$messageId.'-reply'] + $comment['reply'];
            }
        }
        return ['recipient'=>$s['agents'][$recipient]['name'], 'deleted'=>isset($card['deleted_at']), 'messages'=>$messages];
    }

    public static function archived(array $s): array
    {
        $cards = Workspace::projectRows($s, 'flashcards');
        $archived = [];
        foreach (array_keys($s['flashcard_threads'] ?? []) as $id) {
            if (isset($cards[$id]['deleted_at'])) {
                $archived[] = ['id'=>(string) $id, 'question'=>$cards[$id]['question']];
            }
        }
        return $archived;
    }

    public static function context(array $s, array $job): array
    {
        $id = $job['flashcard_id'];
        $card = self::card($s, $id);
        $previous = [];
        foreach ($s['flashcard_threads'][$id] as $message=>$comment) {
            if ($message === $job['message_id']) {
                break;
            }
            $previous[] = $comment;
        }
        $history = [];
        foreach (array_slice($previous, -4) as $comment) {
            $turn = ['user'=>mb_strcut($comment['text'], 0, 1600)];
            if (isset($comment['reply'])) {
                $turn['assistant'] = mb_strcut($comment['reply']['text'], 0, 1600);
            }
            $history[] = $turn;
        }

        return ['flashcard'=>['id'=>$id, 'project_title'=>$s['projects'][$card['project'] ?? '']['title'] ?? null]
                + array_intersect_key($card, array_flip(['question','answer','tags','agent','project','deleted_at'])),
            'previous_comments'=>$history];
    }

    public static function reply(array &$s, array $job, string $text): void
    {
        $author = $job['agent'];
        $s['flashcard_threads'][$job['flashcard_id']][$job['message_id']]['reply'] = [
            'author'=>$author, 'author_name'=>$s['agents'][$author]['name'],
            'text'=>Workspace::text($text, 24000), 'at'=>date(DATE_ATOM),
        ];
    }

    /** A removed assistant may have lost access while its model was still responding. */
    public static function redirect(array &$s, string $id, array $job): bool
    {
        if (!isset($job['flashcard_id'], $s['agents'][$job['agent']]['deleted_at'])) {
            return false;
        }
        $card = $s['flashcards'][$job['flashcard_id']];
        if (isset($s['projects'][$card['project'] ?? '']['deleted_at'])
            || isset($s['flashcard_threads'][$job['flashcard_id']][$job['message_id']]['reply'])) {
            return false;
        }
        $s['jobs'][$id]['agent'] = self::recipient($s, $card);
        $s['jobs'][$id]['status'] = 'queued';
        return true;
    }

    private static function card(array $s, string $id): array
    {
        return Workspace::item(Workspace::projectRows($s, 'flashcards'), $id);
    }

    private static function recipient(array $s, array $card): string
    {
        $agent = $card['agent'] ?? 'master';
        $assistant = $s['agents'][$agent] ?? null;
        return $assistant !== null && !isset($assistant['deleted_at']) && empty($assistant['mission_agent']) ? $agent : 'master';
    }
}
