<?php
declare(strict_types=1);

namespace Tests\Support;

use Atelier\Application\ConsoleView;
use Atelier\Bootstrap;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

abstract class WorkspaceTestCase extends TestCase
{
    protected Bootstrap $app;
    protected ConsoleView $view;

    protected function setUp(): void
    {
        parent::setUp();
        $directory = sys_get_temp_dir().'/atelier-pest-'.bin2hex(random_bytes(6));
        $this->app = new Bootstrap($directory);
        $this->view = new ConsoleView($this->app->catalog, $this->app->tools);
    }

    protected function tearDown(): void
    {
        if (isset($this->app) && is_dir($this->app->dir)) {
            $directory = $this->app->dir;
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($directory);
        }
        parent::tearDown();
    }

    protected function tool(string $name, array $arguments = [], string $actor = 'master'): mixed
    {
        return $this->app->store->change(fn (&$state) => $this->app->tools->run($state, $actor, $name, $arguments));
    }
}
