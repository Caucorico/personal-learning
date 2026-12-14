<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Http;

use DomainException;
use InvalidArgumentException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\{JsonResponse, Response};
use Symfony\Component\HttpFoundation\Exception\{JsonException, RequestExceptionInterface};
use Symfony\Component\HttpKernel\Event\{ExceptionEvent, RequestEvent, ResponseEvent};
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, BadRequestHttpException, MethodNotAllowedHttpException, NotFoundHttpException};
use Symfony\Component\HttpKernel\KernelEvents;
use TypeError;

final class HttpSubscriber implements EventSubscriberInterface
{
    public function __construct(private BrowserSession $browserSession, private string $webHost) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [['restrictOrigin', 256], ['requireWebUser', 0]],
            KernelEvents::EXCEPTION => ['renderError', 0],
            KernelEvents::RESPONSE => 'addSecurityHeaders',
        ];
    }

    public function requireWebUser(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->getString('_route');
        if (($route === 'atelier_action' || str_starts_with($route, 'atelier_api_'))
            && $this->browserSession->username($request) === null) {
            $event->setResponse(new JsonResponse(['error' => 'Connecte-toi pour accéder à l’atelier.'], 401));
        }
    }

    public function restrictOrigin(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $allowedHosts = ['127.0.0.1', 'localhost', '[::1]'];
        if ($this->webHost !== '') {
            $allowedHosts[] = $this->webHost;
        }
        $origin = $request->headers->get('Origin');
        // The isolated Mermaid documents use an opaque origin to read their scripts.
        $mermaidScript = $origin === 'null'
            && in_array($request->getPathInfo(), ['/mermaid-renderer.js', '/mermaid-viewer.js'], true)
            && in_array($request->getMethod(), ['GET', 'HEAD'], true);
        if (!in_array($request->getHost(), $allowedHosts, true)
            || ($origin !== null && $origin !== $request->getSchemeAndHttpHost() && !$mermaidScript)) {
            $event->setResponse(new Response('Origine refusée.', 403));
        }
    }

    public function renderError(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof NotFoundHttpException || $error instanceof MethodNotAllowedHttpException) {
            $response = new Response('Page inconnue.', 404);
        } elseif ($error instanceof AccessDeniedHttpException) {
            $response = new JsonResponse(['error' => $error->getMessage()], 403);
        } elseif ($error instanceof DomainException || $error instanceof InvalidArgumentException || $error instanceof TypeError
            || $error instanceof JsonException || $error instanceof RequestExceptionInterface || $error instanceof BadRequestHttpException) {
            $response = new JsonResponse(['error' => $error->getMessage()], 400);
        } else {
            error_log($error->getMessage());
            $response = new JsonResponse(['error' => 'Le serveur n’a pas pu traiter la demande.'], 500);
        }
        $event->allowCustomResponseCode();
        $event->setResponse($response);
    }

    public function addSecurityHeaders(ResponseEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        if (in_array($route, ['atelier_asset', 'atelier_mcp'], true)) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'no-store');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $policy = "default-src 'self'; style-src 'self'; script-src 'self'; frame-ancestors 'none'; base-uri 'none'";
        $headers->set('Content-Security-Policy', match ($route) {
            'atelier_home' => $policy."; img-src 'self' data:",
            'atelier_mermaid_renderer', 'atelier_mermaid_viewer' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'self'; frame-ancestors 'self'; base-uri 'none'; sandbox allow-scripts",
            default => $policy,
        });
    }
}
