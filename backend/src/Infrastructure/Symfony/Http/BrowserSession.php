<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Http;

use Atelier\Infrastructure\WebUsers;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class BrowserSession
{
    public const LIFETIME = 43200;

    public function __construct(private WebUsers $users) {}

    public function username(Request $request): ?string
    {
        if (!$request->hasPreviousSession()) {
            return null;
        }

        $session = $request->getSession();
        $id = $session->get('web_user_id');

        return is_int($id) && $session->get('web_login_expires', 0) > time() ? $this->users->username($id) : null;
    }

    public function signIn(SessionInterface $session, int $userId): void
    {
        $this->clear($session);
        $session->set('web_user_id', $userId);
        $session->set('web_login_expires', time() + self::LIFETIME);
    }

    public function clear(SessionInterface $session): void
    {
        if (!$session->invalidate()) {
            throw new RuntimeException('Renouvellement de la session web impossible.');
        }
    }

    public function csrfToken(SessionInterface $session): string
    {
        $token = $session->get('csrf');
        if ($token === null) {
            $token = bin2hex(random_bytes(24));
            $session->set('csrf', $token);
        }

        return $token;
    }

    public function requireCsrf(Request $request): void
    {
        $token = $request->hasPreviousSession() ? $request->getSession()->get('csrf') : null;
        if (!is_string($token) || !hash_equals($token, $request->headers->get('X-CSRF-Token', ''))) {
            throw new AccessDeniedHttpException('Jeton de sécurité invalide. Recharge la page.');
        }
    }
}
