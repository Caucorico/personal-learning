<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Http;

use Atelier\Infrastructure\WebUsers;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/auth', name: 'atelier_auth_', methods: ['POST'])]
final class AuthController
{
    public function __construct(private WebUsers $users, private BrowserSession $browserSession) {}

    #[Route('/login', name: 'login')]
    public function login(Request $request): Response
    {
        $this->browserSession->requireCsrf($request);
        $body = $request->toArray();
        if (!$this->users->allowLoginAttempt()) {
            return new JsonResponse(['error' => 'Trop de tentatives. Réessaie dans une minute.'], 429, ['Retry-After' => (string) WebUsers::LOGIN_WINDOW]);
        }

        $username = $body['username'] ?? '';
        $password = $body['password'] ?? '';
        $id = is_string($username) && is_string($password) ? $this->users->authenticate($username, $password) : null;
        if ($id === null) {
            return new JsonResponse(['error' => 'Identifiant ou mot de passe incorrect.'], 401);
        }

        $this->browserSession->signIn($request->getSession(), $id);

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/logout', name: 'logout')]
    public function logout(Request $request): Response
    {
        $this->browserSession->requireCsrf($request);
        $this->browserSession->clear($request->getSession());

        return new JsonResponse(['ok' => true]);
    }
}
