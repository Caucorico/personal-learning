<?php
declare(strict_types=1);

use Atelier\Infrastructure\Symfony\Kernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

$kernel = Kernel::fromEnvironment();
$request = Request::createFromGlobals();
if (PHP_SAPI === 'cli-server') {
    // The PHP development server reports existing assets as the executing script.
    $request->server->set('SCRIPT_FILENAME', __FILE__);
    $request->server->set('SCRIPT_NAME', '/index.php');
}
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
