<?php
declare(strict_types=1);

namespace Atelier;

use Atelier\Application\{Catalog,Engine,Tools,Workspace};
use Atelier\Infrastructure\{ClaudeModel,Curriculum,JsonStore,LocalModel,ResponsesModel,Telegram};
use Atelier\Port\Model;
use DomainException;

final class Bootstrap
{
    public readonly string $dir;
    public readonly JsonStore $store;
    public readonly Catalog $catalog;
    public readonly Curriculum $program;
    public readonly Tools $tools;
    public readonly Engine $engine;
    public readonly ?Telegram $telegram;

    public function __construct(?string $dir = null)
    {
        $root = dirname(__DIR__, 2);
        date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Paris');
        $this->dir = $dir ?? (getenv('APP_DATA') ?: $root.'/var');
        $this->store = new JsonStore($this->dir, Workspace::initial());
        $this->catalog = new Catalog(getenv('MODEL_CATALOG') ?: '[]');
        $this->program = new Curriculum($root.'/plan_electronique_advent_of_code_365_jours.json');
        $token = getenv('TELEGRAM_BOT_TOKEN');
        $chat = getenv('TELEGRAM_CHAT_ID');
        $this->telegram = $token ? new Telegram($this->store,$token,trim($chat ?: '')) : null;
        $this->tools = new Tools($this->program,$this->telegram?->hasPrivateChat() ?? false);
        $this->engine = new Engine($this->store,$this->tools,$this->catalog,self::model(...));
    }

    private static function model(string $provider): Model
    {
        if ($provider === 'local') {
            return new LocalModel();
        }
        $key = getenv(strtoupper($provider).'_API_KEY') ?: throw new DomainException('Clé du fournisseur absente.');
        return match ($provider) {
            'openai'=>new ResponsesModel('https://api.openai.com/v1',$key),
            'mistral'=>new ResponsesModel('https://api.mistral.ai/v1',$key),
            'anthropic'=>new ClaudeModel($key),
            default=>throw new DomainException('Fournisseur inconnu.'),
        };
    }
}
