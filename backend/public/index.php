<?php
declare(strict_types=1);

use Atelier\{Bootstrap,Application\Agenda,Application\ConsoleView,Application\DecisionTimeline,Application\Workspace,Infrastructure\Mcp};
use Symfony\Component\HttpFoundation\{Request,Response,JsonResponse};

require dirname(__DIR__).'/vendor/autoload.php';
$request = Request::createFromGlobals();
$path = parse_url($request->getRequestUri(), PHP_URL_PATH);
try {
    $host = strtolower($request->getHost());
    $allowed = in_array($host,['127.0.0.1','localhost','[::1]'],true);
    $origin = $request->headers->get('Origin');
    if (!$allowed || ($origin !== null && $origin !== $request->getSchemeAndHttpHost())) {
        (new Response('Origine refusée.',403))->send();
        return;
    }
    if (in_array($path,['/app.css','/app.js'],true)) {
        $asset = __DIR__.$path;
        if (!is_file($asset)) {
            (new Response('Ressource introuvable.',404))->send();
            return;
        }
        (new Response(file_get_contents($asset),200,[
            'Content-Type'=>$path === '/app.css' ? 'text/css' : 'application/javascript',
            'Cache-Control'=>'no-cache',
        ]))->send();
        return;
    }
    $app = new Bootstrap();
    if ($path === '/mcp') {
        Mcp::handle($app,$request)->send();
        return;
    }
    session_set_cookie_params(['httponly'=>true,'samesite'=>'Strict','secure'=>$request->isSecure()]);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    $csrf = $_SESSION['csrf'];
    session_write_close();
    $view = new ConsoleView($app->catalog,$app->tools);
    if ($path === '/' && $request->isMethod('GET')) {
        ob_start();
        require dirname(__DIR__).'/templates/atelier.php';
        $response = new Response(ob_get_clean());
    } elseif ($path === '/api/state' && $request->isMethod('GET')) {
        $response = new JsonResponse($view->snapshot($app->store->read(),$request->query->get('events') === 'preview' ? 4 : 200));
    } elseif ($path === '/api/agenda' && $request->isMethod('GET')) {
        $start = $request->query->all()['start'] ?? '';
        if (!is_string($start)) {
            throw new DomainException('Date de début attendue au format AAAA-MM-JJ.');
        }
        $response = new JsonResponse(Agenda::week($app->store->read()['agenda'],$start));
    } elseif ($path === '/api/events' && $request->isMethod('GET')) {
        $response = new JsonResponse($view->events($app->store->read(),$request->query->all()));
    } elseif (preg_match('~^/api/events/([1-9][0-9]*)/trace$~D',$path,$match) && $request->isMethod('GET')) {
        $trace = $view->eventTrace($app->store,(int)$match[1]);
        $response = $trace === null
            ? new JsonResponse(['error'=>'Trace indisponible pour cet événement.'],404)
            : JsonResponse::fromJsonString(json_encode($trace,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
    } elseif ($path === '/api/telegram' && $request->isMethod('GET')) {
        $response = new JsonResponse($view->telegramMessages($app->store->read()));
    } elseif ($path === '/api/usage' && $request->isMethod('GET')) {
        $response = new JsonResponse($view->usage($app->store->read(),(string)$request->query->get('period','month')));
    } elseif ($path === '/api/statistics' && $request->isMethod('GET')) {
        $response = new JsonResponse($view->usageStatistics($app->store->read(),(string)$request->query->get('period','budget')));
    } elseif ($path === '/api/statistics/decisions' && $request->isMethod('GET')) {
        $response = new JsonResponse($view->decisionStatistics($app->store->read(),(string)$request->query->get('period','budget')));
    } elseif ($path === '/api/statistics/decisions/timeline' && $request->isMethod('GET')) {
        $response = new JsonResponse(DecisionTimeline::forRange($app->store->read(),$request->query->all()));
    } elseif ($path === '/api/program' && $request->isMethod('GET')) {
        Workspace::activeItem($app->store->read()['projects'],'electronique');
        $lesson = $request->query->get('lesson');
        $response = new JsonResponse($lesson ? $app->program->lesson($lesson) : $app->program->modules());
    } elseif ($path === '/api/work' && $request->isMethod('GET')) {
        $response = new JsonResponse(Workspace::work($app->store->read(),(string)$request->query->get('id')));
    } elseif ($path === '/api/action' && $request->isMethod('POST')) {
        if (!hash_equals($csrf,$request->headers->get('X-CSRF-Token',''))) {
            (new Response('',403))->send();
            return;
        }
        $body = $request->toArray();
        $value = $view->submitAction($app->store,$body['action'] ?? '',$body['args'] ?? []);
        $response = new JsonResponse(['result'=>$value]);
    } else {
        $response = new Response('Page inconnue.',404);
    }
} catch (DomainException|InvalidArgumentException|TypeError|\Symfony\Component\HttpFoundation\Exception\JsonException $e) {
    $response = new JsonResponse(['error'=>$e->getMessage()],400);
} catch (Throwable $e) {
    error_log($e->getMessage());
    $response = new JsonResponse(['error'=>'Le serveur n’a pas pu traiter la demande.'],500);
}
$response->headers->set('Cache-Control','no-store');
$response->headers->set('X-Content-Type-Options','nosniff');
$response->headers->set('Content-Security-Policy',"default-src 'self'; style-src 'self'; script-src 'self'; frame-ancestors 'none'; base-uri 'none'");
$response->send();
