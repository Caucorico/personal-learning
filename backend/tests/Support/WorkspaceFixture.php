<?php
declare(strict_types=1);

namespace Tests\Support;

use Atelier\Application\{Catalog, Engine, Tools, Workspace};
use Atelier\Infrastructure\{Curriculum, JsonStore, ModelFactory};

final class WorkspaceFixture
{
    public readonly JsonStore $store;
    public readonly Catalog $catalog;
    public readonly Curriculum $program;
    public readonly Tools $tools;
    public readonly Engine $engine;

    public function __construct(public readonly string $dir)
    {
        $root = dirname(__DIR__, 3);
        date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Paris');
        $this->store = new JsonStore($this->dir, Workspace::initial());
        $this->catalog = new Catalog('[]');
        $this->program = new Curriculum($root.'/plan_electronique_advent_of_code_365_jours.json');
        $this->tools = new Tools($this->program, false);
        $this->engine = new Engine($this->store, $this->tools, $this->catalog, (new ModelFactory([]))(...));
    }
}
