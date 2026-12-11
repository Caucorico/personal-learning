<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Http;

use Atelier\Application\ConsoleView;
use Atelier\Port\StateStore;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class BrowserController
{
    public function __construct(private string $projectDir, private ConsoleView $view, private StateStore $store) {}

    #[Route('/', name: 'atelier_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        $csrf = $this->csrfToken($request->getSession());
        ob_start();
        try {
            require $this->projectDir.'/templates/atelier.php';
            return new Response(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    #[Route('/{asset}', name: 'atelier_asset', requirements: ['asset' => 'app\.(?:js|css)'])]
    public function asset(string $asset): Response
    {
        $path = $this->projectDir.'/public/'.$asset;
        if (!is_file($path)) {
            return new Response('Ressource introuvable.', 404);
        }

        return new Response(file_get_contents($path), 200, [
            'Content-Type' => $asset === 'app.css' ? 'text/css' : 'application/javascript',
            'Cache-Control' => 'no-cache',
        ]);
    }

    #[Route('/api/action', name: 'atelier_action', methods: ['POST'])]
    public function action(Request $request): Response
    {
        $session = $request->getSession();
        $csrf = $this->csrfToken($session);
        $session->save();
        if (!hash_equals($csrf, $request->headers->get('X-CSRF-Token', ''))) {
            return new Response('', 403);
        }

        $body = $request->toArray();
        $result = $this->view->submitAction($this->store, $body['action'] ?? '', $body['args'] ?? []);

        return new JsonResponse(['result' => $result]);
    }

    private function csrfToken(SessionInterface $session): string
    {
        $token = $session->get('csrf');
        if ($token === null) {
            $token = bin2hex(random_bytes(24));
            $session->set('csrf', $token);
        }

        return $token;
    }
}
