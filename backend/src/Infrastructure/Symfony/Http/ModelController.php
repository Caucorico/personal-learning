<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Http;

use Atelier\Infrastructure\{ModelDiscovery, ModelRegistry};
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/model-connections', name: 'atelier_api_model_connections_')]
final class ModelController
{
    public function __construct(
        private ModelRegistry $registry,
        private ModelDiscovery $discovery,
        private BrowserSession $browserSession,
    ) {}

    #[Route('', name: 'list', methods: ['GET'])]
    public function connections(): JsonResponse
    {
        return new JsonResponse($this->registry->connections());
    }

    #[Route('', name: 'save', methods: ['POST'])]
    public function saveConnection(Request $request): JsonResponse
    {
        $this->browserSession->requireCsrf($request);
        $request->getSession()->save();
        return new JsonResponse($this->registry->saveConnection($request->toArray()));
    }

    #[Route('/{id}/models', name: 'discover', methods: ['GET'])]
    public function discover(Request $request, string $id): JsonResponse
    {
        $request->getSession()->save();
        ['provider'=>$provider, 'key'=>$key] = $this->registry->credentials($id);
        return new JsonResponse($this->discovery->discover($provider, $key));
    }

    #[Route('/{id}/models', name: 'save_model', methods: ['POST'])]
    public function saveModel(Request $request, string $id): JsonResponse
    {
        $this->browserSession->requireCsrf($request);
        $request->getSession()->save();
        return new JsonResponse(['id'=>$this->registry->saveModel($id, $request->toArray())]);
    }
}
