<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Http;

use Atelier\Application\{Agenda, ConsoleView, DecisionTimeline, Engine, FlashcardDiscussion, Flashcards, Prompts, Workspace};
use Atelier\Port\{Program, StateStore};
use DomainException;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api', name: 'atelier_api_', methods: ['GET'])]
final class ApiController
{
    public function __construct(private StateStore $store, private ConsoleView $view, private Program $program, private Engine $engine) {}

    #[Route('/state', name: 'state')]
    public function state(Request $request): JsonResponse
    {
        return new JsonResponse($this->view->snapshot($this->store->read(), $request->query->get('events') === 'preview' ? 4 : 200));
    }

    #[Route('/prompts', name: 'prompts')]
    public function prompts(Request $request): JsonResponse
    {
        return new JsonResponse(Prompts::agents($this->store->read(), $request->query->all()['page'] ?? 1));
    }

    #[Route('/prompts/{agent}', name: 'assistant_prompts')]
    public function assistantPrompts(Request $request, string $agent): JsonResponse
    {
        return new JsonResponse(Prompts::index($this->store->read(), $agent,
            $request->query->get('situation'), $request->query->all()['page'] ?? 1));
    }

    #[Route('/prompts/{agent}/{situation}/{id}', name: 'prompt_version', requirements: ['id' => '[1-9][0-9]*'])]
    public function promptVersion(string $agent, string $situation, string $id): JsonResponse
    {
        return new JsonResponse(Prompts::version($this->store->read(), $agent, $situation, (int) $id));
    }

    #[Route('/rooms/{room}/context', name: 'room_context')]
    public function roomContext(string $room): JsonResponse
    {
        return new JsonResponse(['context'=>$this->engine->roomContext($this->store->read(), $room)]);
    }

    #[Route('/agenda', name: 'agenda')]
    public function agenda(Request $request): JsonResponse
    {
        $start = $request->query->all()['start'] ?? '';
        if (!is_string($start)) {
            throw new DomainException('Date de début attendue au format AAAA-MM-JJ.');
        }

        return new JsonResponse(Agenda::week($this->store->read()['agenda'], $start));
    }

    #[Route('/flashcards', name: 'flashcards')]
    public function flashcards(): JsonResponse
    {
        $state = $this->store->read();
        $now = time();
        return new JsonResponse([
            'cards' => Flashcards::deck($state, $now),
            'chains' => Flashcards::chains($state, $now),
            'target_retention' => Flashcards::TARGET_RETENTION,
            'archived_discussions' => FlashcardDiscussion::archived($state),
        ]);
    }

    #[Route('/flashcards/{id}/discussion', name: 'flashcard_discussion')]
    public function flashcardDiscussion(string $id): JsonResponse
    {
        return new JsonResponse(FlashcardDiscussion::read($this->store->read(), $id));
    }

    #[Route('/events', name: 'events')]
    public function events(Request $request): JsonResponse
    {
        return new JsonResponse($this->view->events($this->store->read(), $request->query->all()));
    }

    #[Route('/events/{id}/trace', name: 'event_trace', requirements: ['id' => '[1-9][0-9]*'])]
    public function eventTrace(string $id): JsonResponse
    {
        $trace = $this->view->eventTrace($this->store, (int) $id);

        return $trace === null
            ? new JsonResponse(['error' => 'Trace indisponible pour cet événement.'], 404)
            : JsonResponse::fromJsonString(json_encode($trace, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    #[Route('/telegram', name: 'telegram')]
    public function telegram(): JsonResponse
    {
        return new JsonResponse($this->view->telegramMessages($this->store->read()));
    }

    #[Route('/usage', name: 'usage')]
    public function usage(Request $request): JsonResponse
    {
        return new JsonResponse($this->view->usage($this->store->read(), $request->query->getString('period', 'month')));
    }

    #[Route('/statistics', name: 'statistics')]
    public function statistics(Request $request): JsonResponse
    {
        return new JsonResponse($this->view->usageStatistics($this->store->read(), $request->query->getString('period', 'budget')));
    }

    #[Route('/statistics/decisions', name: 'decisions')]
    public function decisions(Request $request): JsonResponse
    {
        return new JsonResponse($this->view->decisionStatistics($this->store->read(), $request->query->getString('period', 'budget')));
    }

    #[Route('/statistics/decisions/timeline', name: 'decision_timeline')]
    public function decisionTimeline(Request $request): JsonResponse
    {
        return new JsonResponse(DecisionTimeline::forRange($this->store->read(), $request->query->all()));
    }

    #[Route('/program', name: 'program')]
    public function program(Request $request): JsonResponse
    {
        Workspace::activeItem($this->store->read()['projects'], 'electronique');
        $lesson = $request->query->get('lesson');

        return new JsonResponse($lesson ? $this->program->lesson($lesson) : $this->program->modules());
    }

    #[Route('/work', name: 'work')]
    public function work(Request $request): JsonResponse
    {
        return new JsonResponse(Workspace::work($this->store->read(), $request->query->getString('id')));
    }
}
