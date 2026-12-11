<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\Workspace;
use Atelier\Port\StateStore;
use Closure;
use RuntimeException;
use Throwable;

final class Telegram
{
    private string $chat;

    public function __construct(private StateStore $store, private string $token, string $chat, private ?Closure $post = null)
    {
        $this->chat = trim($chat);
    }

    public function isConfigured(): bool
    {
        return (bool) $this->token;
    }

    public function hasPrivateChat(): bool
    {
        return $this->isConfigured() && preg_match('/^[1-9][0-9]*$/D', $this->chat) === 1;
    }

    private function request(string $method, array $args): mixed
    {
        $post = $this->post ?? Http::json(...);
        $response = $post('https://api.telegram.org/bot'.$this->token.'/'.$method, [], $args);
        if (($response['ok'] ?? false) !== true) {
            throw new RuntimeException('Requête Telegram non confirmée.', (int)($response['error_code'] ?? 0));
        }
        return $response['result'] ?? null;
    }

    private function sendText(string $chat, string $text): void
    {
        $message = $this->request('sendMessage', ['chat_id'=>$chat,'text'=>$text]);
        if (!isset($message['message_id'])) {
            throw new RuntimeException('Réponse Telegram sans confirmation du message.');
        }
    }

    public function tick(): void
    {
        if ($this->hasPrivateChat()) {
            $this->deliver();
        }
        $updates = $this->request('getUpdates',['offset'=>$this->store->read()['telegramOffset'],'limit'=>20,'timeout'=>0,'allowed_updates'=>['message']]);
        if (!is_array($updates)) {
            throw new RuntimeException('Liste des messages Telegram illisible.');
        }
        foreach ($updates as $update) {
            $idRequest = $this->store->change(function (&$s) use ($update) {
                if ($update['update_id'] < $s['telegramOffset']) {
                    return null;
                }
                $s['telegramOffset'] = $update['update_id']+1;
                $m = $update['message'] ?? [];
                $chat = (string)($m['chat']['id'] ?? '');
                $text = trim($m['text'] ?? '');
                if (($m['chat']['type'] ?? '') !== 'private' || $chat === '' || $text === '') {
                    return null;
                }
                if ($this->hasPrivateChat() && $chat !== $this->chat) {
                    return null;
                }
                if ($text === '/id') {
                    return $chat;
                }
                if ($this->hasPrivateChat() && $chat === $this->chat) {
                    Workspace::message($s,null,'user',$text);
                }
                return null;
            });
            if ($idRequest !== null) {
                $this->sendText($idRequest, 'TELEGRAM_CHAT_ID='.$idRequest);
            }
        }
    }

    private function deliver(): void
    {
        foreach ($this->store->read()['outbox'] as $id=>$m) {
            if ($m['status'] !== 'queued') {
                continue;
            }
            if (($m['retry_at'] ?? 0) > time()) {
                break;
            }
            $claimed = $this->store->change(static function (&$s) use ($id) {
                if ($s['outbox'][$id]['status'] !== 'queued') {
                    return false;
                }
                $s['outbox'][$id]['status'] = 'sending';
                return true;
            });
            if (!$claimed) {
                continue;
            }
            try {
                $this->sendText($this->chat, $m['text']);
            } catch (Throwable $e) {
                $code = $e->getCode();
                $this->store->change(static function (&$s) use ($id,$code,$e) {
                    if ($code === 429) {
                        $s['outbox'][$id]['status'] = 'queued';
                        $s['outbox'][$id]['retry_at'] = time()+60;
                        Workspace::event($s,'telegram','Limite Telegram atteinte. Envoi différé.');
                        return;
                    }
                    $reason = match ($code) {
                        400 => 'Telegram a refusé le message (400). Vérifie le chat privé et démarre la conversation avec le bot.',
                        401, 404 => 'Telegram a refusé la requête ('.$code.'). Vérifie le jeton du bot.',
                        403 => 'Telegram a refusé l’accès au chat (403). Vérifie que le bot peut t’écrire.',
                        default => 'Livraison Telegram non confirmée.',
                    };
                    $s['outbox'][$id]['status'] = in_array($code,[400,401,403,404],true) ? 'failed' : 'unknown';
                    Workspace::event($s,'erreur',$reason,details:array_filter(['source'=>'Telegram','error'=>$e->getMessage(),'code'=>$code]));
                });
                if ($code === 429) {
                    break;
                }
                continue;
            }
            $this->store->change(static function (&$s) use ($id) {
                $s['outbox'][$id]['status'] = 'sent';
                Workspace::event($s,'telegram','Message accepté par Telegram.');
            });
        }
    }
}
