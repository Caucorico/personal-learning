<?php
declare(strict_types=1);

use Atelier\Application\{ConsoleView,Engine,Tools,Workspace};
use Atelier\Infrastructure\Telegram;
use Atelier\Port\Model;

function telegramUpdate(int $id, int $chat, string $text, string $type = 'private'): array
{
    return ['update_id' => $id, 'message' => ['chat' => ['id' => $chat, 'type' => $type], 'text' => $text]];
}

beforeEach(function () {
    $this->incoming = [];
    $this->sent = [];
    $this->sendResult = ['ok' => true, 'result' => ['message_id' => 12]];
    $this->pollFails = false;
    $this->api = function ($url, $headers, $body) {
        if (str_ends_with($url, '/getUpdates')) {
            if ($this->pollFails) {
                throw new RuntimeException('Conflit de polling simulé.', 409);
            }
            return ['ok' => true, 'result' => $this->incoming];
        }

        $this->sent[] = $body;
        return $this->sendResult;
    };
    $this->telegram = new Telegram($this->app->store, 'fixture', '111', $this->api);
    $this->tools = new Tools($this->app->program, $this->telegram->hasPrivateChat());
    $this->view = new ConsoleView($this->app->catalog, $this->tools);
    $this->publish = fn (string $text) => $this->app->store->change(
        fn (&$state) => $this->tools->run($state, 'master', 'send_message', ['text' => $text]),
    );
});

it('répond une seule fois à /id en privé pendant la configuration', function () {
    $setup = new Telegram($this->app->store, 'fixture', 'nom_utilisateur', $this->api);
    $tools = new Tools($this->app->program, $setup->hasPrivateChat());
    $this->incoming = [
        telegramUpdate(1, 111, '/id'),
        telegramUpdate(2, 111, 'Bonjour'),
        telegramUpdate(3, -100, '/id', 'group'),
    ];

    $setup->tick();
    $setup->tick();

    expect($tools->definitions('master'))->not->toHaveKey('send_message');
    expect($this->sent)->toBe([['chat_id' => '111', 'text' => 'TELEGRAM_CHAT_ID=111']]);
    expect($this->app->store->read()['jobs'])->toBeEmpty();
});

it('met le message Telegram en file et le garde hors des salons web', function () {
    $outgoing = ($this->publish)('Texte réservé à Telegram');

    $state = $this->app->store->read();
    $web = $this->view->snapshot($state)['messages'];

    expect($outgoing['status'])->toBe('queued');
    expect($state['messages'])->toHaveKey($outgoing['message']);
    expect(array_column($web, 'text'))->not->toContain('Texte réservé à Telegram');
});

it('confirme l’envoi même lorsque la lecture des réponses échoue', function () {
    $outgoing = ($this->publish)('Texte réservé à Telegram');
    $this->pollFails = true;

    expect(fn () => $this->telegram->tick())->toThrow(static function (RuntimeException $error) {
        expect($error->getMessage())->toBe('Conflit de polling simulé.');
        expect($error->getCode())->toBe(409);
    });

    $entry = $this->app->store->read()['outbox'][$outgoing['message'].'-0'];
    expect($entry['status'])->toBe('sent');
    expect($this->sent)->toBe([['chat_id' => '111', 'text' => 'Texte réservé à Telegram']]);
});

it('transmet au Master uniquement les messages du chat privé configuré', function () {
    $this->incoming = [
        telegramUpdate(4, 222, '/id'),
        telegramUpdate(5, 222, 'Autre conversation'),
        telegramUpdate(6, -2, 'Message de groupe', 'group'),
        telegramUpdate(7, 111, 'Ma réponse'),
    ];

    $this->telegram->tick();

    $jobs = array_values($this->app->store->read()['jobs']);
    expect($this->sent)->toBeEmpty();
    expect($jobs)->toHaveCount(1);
    expect($jobs[0]['origin'])->toBe('telegram');
    expect($jobs[0]['text'])->toBe('Ma réponse');
});

it('signale un envoi refusé dans le journal', function () {
    $outgoing = ($this->publish)('Envoi refusé');
    $this->sendResult = ['ok' => false, 'error_code' => 403];

    $this->telegram->tick();

    $state = $this->app->store->read();
    expect($state['outbox'][$outgoing['message'].'-0']['status'])->toBe('failed');
    expect(end($state['events'])['text'])->toContain('403');
});

it('évite un nouvel envoi après une livraison non confirmée', function () {
    $outgoing = ($this->publish)('Envoi incertain');
    $this->sendResult = ['ok' => true, 'result' => []];

    $this->telegram->tick();
    $this->telegram->tick();

    expect($this->app->store->read()['outbox'][$outgoing['message'].'-0']['status'])->toBe('unknown');
    expect($this->sent)->toHaveCount(1);
});

it('diffère la prochaine tentative lorsque Telegram impose une limite', function () {
    $outgoing = ($this->publish)('Envoi différé');
    $this->sendResult = ['ok' => false, 'error_code' => 429];

    $this->telegram->tick();
    $this->telegram->tick();

    $entry = $this->app->store->read()['outbox'][$outgoing['message'].'-0'];
    expect($entry['status'])->toBe('queued');
    expect($entry['retry_at'])->toBeGreaterThan(time());
    expect($this->sent)->toHaveCount(1);
});

it('sépare les historiques et renvoie la réponse directe sur son canal', function () {
    $previous = array_map(static fn (int $i) => "Historique Telegram $i", range(1,21));
    $this->app->store->change(static function (&$state) use ($previous) {
        foreach ($previous as $text) {
            Workspace::message($state, null, 'master', $text);
        }
    });
    $this->incoming = [telegramUpdate(7, 111, 'Ma réponse')];
    $this->telegram->tick();
    $this->app->store->change(static fn (&$state) => Workspace::message($state, 'general', 'user', 'Question du salon'));
    $model = new class implements Model {
        public array $contexts = [];
        public array $tools = [];
        public array $results = [];

        public function respond(array $config, string $system, array $history, array $tools, ?Closure $trace = null): array
        {
            $context = json_decode($history[0]['content'], true, 512, JSON_THROW_ON_ERROR);
            $channel = $context['channel'];
            $this->contexts[$channel] = $context;
            $this->tools[$channel] = array_column($tools, 'name');
            $call = $channel === 'telegram'
                ? ['name' => 'post_to_room', 'args' => ['room_id' => 'general', 'text' => 'Publication croisée interdite']]
                : ['name' => 'send_message', 'args' => ['text' => 'Envoi Telegram demandé sur le web']];
            $calls = [['id' => 'test'] + $call];
            if ($channel === 'telegram') {
                $calls[] = ['id' => 'telegram-history', 'name' => 'get_telegram_history', 'args' => []];
            }

            return [
                'text' => 'Réponse directe '.$channel, 'counts' => ['input' => 0, 'output' => 0], 'items' => [],
                'calls' => count($history) === 1 ? $calls : [],
            ];
        }

        public function result(string $callId, string $output): array
        {
            $this->results[$callId] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            return ['id' => $callId, 'output' => $output];
        }
    };
    $engine = new Engine($this->app->store, $this->tools, $this->app->catalog, fn () => $model);
    $engine->next();
    $engine->next();

    $state = $this->app->store->read();
    $web = array_column($this->view->snapshot($state)['messages'], 'text');
    $chat = array_column($this->view->telegramMessages($state), 'text');

    expect($web)->toContain('Réponse directe web');
    expect($web)->not->toContain('Ma réponse');
    expect($web)->not->toContain('Réponse directe telegram');
    expect($web)->not->toContain('Publication croisée interdite');
    expect($chat)->toContain('Réponse directe telegram')->not->toContain('Question du salon');
    expect($model->contexts['telegram']['room_id'])->toBeNull();
    expect($model->contexts['telegram'])->not->toHaveKey('tool_cache');
    expect($model->tools['telegram'])->toContain('get_telegram_history')->not->toContain('post_to_room','get_room_history');
    expect($model->tools['web'])->not->toContain('get_telegram_history');
    expect(array_column($model->contexts['telegram']['recent_messages'], 'text'))->toBe([...$previous, 'Ma réponse']);
    expect(array_column($model->contexts['web']['recent_messages'], 'text'))->not->toContain('Ma réponse');
    $page = $model->results['telegram-history'];
    expect(array_column($page['messages'], 'text'))->toBe([...array_slice($previous, -19), 'Ma réponse']);
    expect($page['next_before'])->toBe($page['messages'][0]['id']);
});

it('reclasse les anciens échanges sans confondre deux textes identiques', function () {
    $legacy = Workspace::initial();
    $old = ['room' => 'general', 'author' => 'user', 'text' => 'Même texte', 'at' => date(DATE_ATOM)];
    $legacy['messages'] = ['web' => $old, 'incoming' => $old, 'outgoing' => array_replace($old, ['author' => 'master'])];
    Workspace::queue($legacy, 'master', 'user', 'Même texte', 'general');
    $telegramJob = Workspace::queue($legacy, 'master', 'user', 'Même texte', 'general');
    $legacy['jobs'][$telegramJob]['origin'] = 'telegram';
    $legacy['outbox']['outgoing-0'] = ['text' => 'Même texte', 'status' => 'sent', 'room' => 'general'];

    Workspace::restoreMessageChannels($legacy);
    $restored = $legacy;
    Workspace::restoreMessageChannels($legacy);

    expect($legacy)->toBe($restored);
    expect(array_column($legacy['messages'], 'channel'))->toBe(['web', 'telegram', 'telegram']);
    expect($legacy['jobs'][$telegramJob]['room'])->toBeNull();
    expect($legacy['jobs'][$telegramJob]['message_id'])->toBe('incoming');
    expect($legacy['outbox']['outgoing-0']['status'])->toBe('sent');
});
