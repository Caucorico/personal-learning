<?php
declare(strict_types=1);

namespace Atelier\Infrastructure;

use Atelier\Application\Workspace;
use Atelier\Port\StateStore;
use Throwable;

final class Telegram
{
    public function __construct(private StateStore $store, private string $token, private string $chat) {}

    public function tick(): void
    {
        $url = 'https://api.telegram.org/bot'.$this->token.'/';
        $updates = Http::json($url.'getUpdates',[],['offset'=>$this->store->read()['telegramOffset'],'limit'=>20,'timeout'=>0,'allowed_updates'=>['message']]);
        foreach ($updates['result'] ?? [] as $update) {
            $this->store->change(function (&$s) use ($update) {
                if ($update['update_id'] < $s['telegramOffset']) {
                    return;
                }
                $s['telegramOffset'] = $update['update_id']+1;
                $m = $update['message'] ?? [];
                if ((string)($m['chat']['id'] ?? '') === $this->chat && ($m['chat']['type'] ?? '') === 'private' && trim($m['text'] ?? '') !== '') {
                    Workspace::message($s,'general','user',$m['text'],true);
                }
            });
        }
        foreach ($this->store->read()['outbox'] as $id=>$m) {
            if ($m['status'] !== 'queued') {
                continue;
            }
            $this->store->change(static function (&$s) use ($id) { $s['outbox'][$id]['status'] = 'sending'; });
            try {
                Http::json($url.'sendMessage',[],['chat_id'=>$this->chat,'text'=>$m['text']]);
                $this->store->change(static function (&$s) use ($id) { $s['outbox'][$id]['status'] = 'sent'; });
            } catch (Throwable $e) {
                $this->store->change(static function (&$s) use ($id) {
                    $s['outbox'][$id]['status'] = 'unknown';
                    Workspace::event($s,'erreur','Livraison Telegram non confirmée.');
                });
            }
        }
    }
}
