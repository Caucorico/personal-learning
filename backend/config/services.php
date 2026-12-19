<?php
declare(strict_types=1);

use Atelier\Application\{Catalog, ConsoleView, Engine, Tools, Workspace};
use Atelier\Infrastructure\{Curriculum, JsonStore, ModelDiscovery, ModelFactory, ModelRegistry, Searxng, Telegram, WebUsers};
use Atelier\Infrastructure\Symfony\{AppSecret, ToolsFactory};
use Atelier\Infrastructure\Symfony\Console\{CreateUserCommand, ImportModelCatalogCommand, VerifyCommand, WakeCommand, WorkCommand};
use Atelier\Infrastructure\Symfony\Http\{ApiController, AuthController, BrowserController, BrowserSession, HttpSubscriber, McpController, ModelController};
use Atelier\Infrastructure\Symfony\Messenger\{RunWorkspaceJobHandler, WorkspaceReceiver};
use Atelier\Port\{Program, StateStore};
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\{env, inline_service, param, service};

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret' => '%env(atelier_secret:APP_SECRET)%',
        'trusted_proxies' => '%env(ATELIER_TRUSTED_PROXY)%',
        'trusted_headers' => ['x-forwarded-for', 'x-forwarded-proto'],
        'messenger' => ['enabled' => true],
        'session' => [
            'handler_id' => null,
            'name' => 'ATELIERSESSID',
            'cookie_secure' => 'auto',
            'cookie_httponly' => true,
            'cookie_samesite' => 'strict',
            'gc_maxlifetime' => BrowserSession::LIFETIME,
        ],
    ]);

    $container->parameters()
        ->set('atelier.default_data_dir', dirname(__DIR__, 2).'/var')
        ->set('atelier.data_dir', env('APP_DATA')->default('atelier.default_data_dir'))
        ->set('env(APP_SECRET)', '')
        ->set('env(ATELIER_TRUSTED_PROXY)', '')
        ->set('env(ATELIER_WEB_HOST)', '')
        ->set('env(ATELIER_DB_DSN)', '')
        ->set('env(ATELIER_DB_USER)', '')
        ->set('env(ATELIER_DB_PASSWORD)', '')
        ->set('atelier.default_catalog', '[]')
        ->set('env(MCP_TOKEN)', '')
        ->set('env(SEARXNG_URL)', '')
        ->set('env(TELEGRAM_BOT_TOKEN)', '')
        ->set('env(TELEGRAM_CHAT_ID)', '')
        ->set('env(OPENAI_API_KEY)', '')
        ->set('env(MISTRAL_API_KEY)', '')
        ->set('env(ANTHROPIC_API_KEY)', '');

    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->set(AppSecret::class)->arg('$dataDir', param('atelier.data_dir'));
    $services->set(JsonStore::class)
        ->arg('$dir', param('atelier.data_dir'))
        ->arg('$initial', Workspace::initial());
    $services->alias(StateStore::class, JsonStore::class);
    $services->set(Curriculum::class)
        ->arg('$file', dirname(__DIR__, 2).'/plan_electronique_advent_of_code_365_jours.json');
    $services->alias(Program::class, Curriculum::class);

    $services->set(Telegram::class)
        ->arg('$token', env('TELEGRAM_BOT_TOKEN'))
        ->arg('$chat', env('TELEGRAM_CHAT_ID'));
    $services->set(Searxng::class)->arg('$url', env('SEARXNG_URL'));
    $services->set(ModelRegistry::class)->args([env('ATELIER_DB_DSN'), env('ATELIER_DB_USER'), env('ATELIER_DB_PASSWORD'),
        '%env(atelier_secret:APP_SECRET)%']);
    $services->set(Catalog::class)->arg('$storedModels', inline_service(Closure::class)
        ->factory([Closure::class, 'fromCallable'])->args([[service(ModelRegistry::class), 'models']]));
    $services->set(Tools::class)
        ->factory([ToolsFactory::class, 'create'])
        ->args([service(Program::class), service(Telegram::class), service(Catalog::class), service(Searxng::class)]);
    $services->set(ConsoleView::class);
    $services->set(ModelFactory::class);
    $services->set(ModelDiscovery::class);
    $services->set(Engine::class)->arg('$resolve', inline_service(Closure::class)
        ->factory([Closure::class, 'fromCallable'])->args([service(ModelFactory::class)]));

    $services->set(WebUsers::class)->args([env('ATELIER_DB_DSN'), env('ATELIER_DB_USER'), env('ATELIER_DB_PASSWORD')]);
    $services->set(BrowserSession::class);
    $services->set(AuthController::class);
    $services->set(BrowserController::class)->arg('$projectDir', param('kernel.project_dir'));
    $services->set(ApiController::class);
    $services->set(ModelController::class);
    $services->set(McpController::class)->arg('$ownerToken', env('MCP_TOKEN'));
    $services->set(HttpSubscriber::class)->arg('$webHost', env('ATELIER_WEB_HOST'));

    $services->set(CreateUserCommand::class);
    $services->set(ImportModelCatalogCommand::class)
        ->arg('$json', env('MODEL_CATALOG')->default('atelier.default_catalog'))
        ->arg('$keys', [
            'openai' => env('OPENAI_API_KEY'),
            'mistral' => env('MISTRAL_API_KEY'),
            'anthropic' => env('ANTHROPIC_API_KEY'),
        ]);
    $services->set(WakeCommand::class);
    $services->set(WorkCommand::class);
    $services->set(RunWorkspaceJobHandler::class);
    $services->set(WorkspaceReceiver::class)->arg('$dataDir', param('atelier.data_dir'))
        ->tag('messenger.receiver', ['alias' => 'atelier']);
    $services->set(VerifyCommand::class)->arg('$projectDir', param('kernel.project_dir'));
};
