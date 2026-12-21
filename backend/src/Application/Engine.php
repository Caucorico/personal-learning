<?php
declare(strict_types=1);

namespace Atelier\Application;

use Atelier\Port\Model;
use Atelier\Port\StateStore;
use Closure;
use DomainException;
use RuntimeException;
use Throwable;

final class Engine
{
    /** @param Closure(string, ?string): Model $resolve */
    public function __construct(private StateStore $store, private Tools $tools, private Catalog $catalog, private Closure $resolve) {}

    /** Caller holds the workspace worker lock for the entire execution, including remote I/O. */
    public function next(): bool
    {
        $picked = $this->claimNext();
        if ($picked === null) {
            return false;
        }
        [$id,$job] = $picked;
        $this->runClaimed($id,$job);
        return true;
    }

    /** @return array{string, array}|null */
    public function claimNext(): ?array
    {
        return $this->store->change(static function (&$s) {
            $firstQueued = $firstUser = null;
            foreach ($s['jobs'] as $key=>$job) {
                $id = (string) $key;
                if ($job['status'] === 'running') {
                    self::markInterrupted($s,$id,$job);
                }
                if ($job['status'] === 'queued') {
                    $firstQueued ??= $id;
                    if ($job['kind'] === 'user') {
                        $firstUser ??= $id;
                    }
                }
            }
            $chosen = $firstUser ?? $firstQueued;
            if ($chosen === null) {
                return null;
            }
            $s['jobs'][$chosen]['status'] = 'running';
            $job = $s['jobs'][$chosen];
            Workspace::event($s,$job['kind'] === 'wake' ? 'réveil' : 'exécution','Début de l’exécution',$job['agent'],$job['mission'],
                ['job'=>$chosen,'trigger'=>$job['kind']]);
            return [$chosen,$job];
        });
    }

    /** Persist the outcome before reporting a processing error to the consumer. */
    public function runClaimed(string $id, array $job): ?Throwable
    {
        $failure = null;
        $details = ['job'=>$id,'trigger'=>$job['kind']];
        if (isset($job['origin'])) {
            $details['channel'] = $job['origin'];
        }
        try {
            $this->execute($id,$job);
            $status = 'done';
            $message = 'Exécution terminée';
        } catch (Throwable $e) {
            $failure = $e;
            $status = 'failed';
            $message = $e instanceof OutputLimitExceeded ? 'Limite de sortie atteinte' : 'Échec de l’exécution';
            $details['error'] = $e->getMessage();
            if ($e->getCode()) {
                $details['code'] = $e->getCode();
            }
        }
        $this->store->change(static function (&$s) use ($id,$job,$status,$message,$details,$failure) {
            $kind = $status === 'done' ? 'fin' : 'erreur';
            if (!Workspace::jobIsActive($s,$job)) {
                $status = 'cancelled';
                $kind = 'interruption';
                $message = 'Exécution annulée après une suppression.';
            }
            if ($status !== 'cancelled' || !FlashcardDiscussion::redirect($s,$id,$job)) {
                $s['jobs'][$id]['status'] = $status;
            }
            if ($status === 'failed' && $job['kind'] === 'user' && $failure instanceof OutputLimitExceeded) {
                $s['jobs'][$id]['response_error'] = $failure->getMessage();
            }
            if ($status !== 'done') {
                self::markMission($s,$job,$status);
            }
            $context = $s['contexts'][$job['agent']] ?? [];
            if ((string) ($context['job'] ?? '') === $id) {
                $details['model'] = $context['model'];
            }
            Workspace::event($s,$kind,$message,$job['agent'],$job['mission'],$details+Budget::executionTotals($s,$id));
        });
        return $failure;
    }

    public function interrupt(string $id): void
    {
        $this->store->change(static function (&$s) use ($id): void {
            $job = $s['jobs'][$id] ?? null;
            if (($job['status'] ?? null) === 'running') {
                self::markInterrupted($s,$id,$job);
            }
        });
    }

    private static function markInterrupted(array &$s, string $id, array $job): void
    {
        $s['jobs'][$id]['status'] = 'interrupted';
        self::markMission($s,$job,'failed');
        // The journal computes totals on read so recovery can commit independently of accounting.
        Workspace::event($s,'interruption','Exécution interrompue.',$job['agent'],$job['mission'],
            ['job'=>$id,'trigger'=>$job['kind']]);
    }

    private function execute(string $id, array $job): void
    {
        $agent = $job['agent'];
        $onTelegram = ($job['origin'] ?? null) === 'telegram';
        $onFlashcard = isset($job['flashcard_id']);
        $room = $onTelegram ? null : $job['room'];
        $privateThread = isset($job['tutor_room']);
        $useConversationHistory = !$onFlashcard && ($agent === 'master' || $room !== null || $privateThread);
        $useToolCache = $useConversationHistory
            && (($agent === 'master' && $job['kind'] === 'wake') || ($room !== null && $job['kind'] === 'user'));
        $situation = Prompts::situation($job);
        $history = $completedTools = [];
        $activeModel = null;
        $published = false;
        $acted = false;
        $askedMaster = false;
        for ($round=0; $round<12; ++$round) {
            $s = $this->store->read();
            if (!Workspace::jobIsActive($s,$job)) {
                return;
            }
            $modelId = $s['agents'][$agent]['model'];
            $cfg = $this->catalog->available($modelId);
            $adapter = ($this->resolve)($cfg['provider'], $cfg['connection_id'] ?? null);
            $assistant = $s['agents'][$agent];
            $missionAgent = !empty($assistant['mission_agent']);
            $available = $this->availableTools($agent,$missionAgent,$onTelegram,$privateThread,$onFlashcard);
            $definitions = array_values($available);
            $prompt = Prompts::active($s,$agent,$situation);
            $system = $prompt['text'];
            if ($modelId !== $activeModel) {
                $context = $this->context($s,$job,$useConversationHistory);
                $context['outils_déjà_exécutés'] = $completedTools;
                $history = [['role'=>'user','content'=>$useConversationHistory ? '' : self::json($context)]];
                $activeModel = $modelId;
            }
            if ($useToolCache) {
                $context['tool_cache'] = $this->tools->statusCache($s,$agent,$available,$id);
            }
            if ($useConversationHistory) {
                $history = self::fitConversationHistory($context,$system,$history,$definitions,$cfg);
            }
            $measurement = self::measure($modelId,$cfg,$system,$history,$definitions)
                + ['at'=>date(DATE_ATOM),'job'=>$id,'prompt_version'=>$prompt['id'],'prompt_situation'=>$situation];
            $usageId = $this->store->change(static function (&$s) use ($agent,$modelId,$cfg,$measurement,$id,$round,$job,$room) {
                if (!Workspace::jobIsActive($s,$job)) {
                    return null;
                }
                $usageId = Budget::reserve($s,$agent,$modelId,$cfg,$id);
                self::saveContext($s,$agent,$room,$measurement);
                Workspace::event($s,'ia','Appel au modèle',$agent,$job['mission'],
                    ['job'=>$id,'model_call'=>$usageId,'round'=>$round+1,'model'=>$modelId,'source'=>$cfg['provider'],
                        'model_trace'=>true,'prompt_version'=>$measurement['prompt_version'],'prompt_situation'=>$measurement['prompt_situation']]);
                return $usageId;
            });
            if ($usageId === null) {
                return;
            }
            try {
                $answer = $adapter->respond($cfg,$system,$history,$definitions,
                    fn(string $part,string $body)=>$this->store->writeModelBody($usageId,$part,$body));
            } catch (Throwable $e) {
                $this->store->change(static function (&$s) use ($usageId,$cfg,$e) {
                    Budget::settle($s,$usageId,$cfg,null);
                    $s['usage'][$usageId]['error'] = $e->getMessage();
                });
                throw $e;
            }
            $outputFailure = ($answer['output_limit_reached'] ?? false) ? new OutputLimitExceeded($cfg['name'],$cfg['output']) : null;
            $reply = !$answer['calls'] && !$published && $job['kind'] === 'user'
                && ($onTelegram || $onFlashcard || $job['room'] !== null) && trim($answer['text']) !== '';
            $missionResult = $missionAgent && !$askedMaster && ($answer['completed'] ?? true) && trim($answer['text']) !== '';
            $decisions = array_map(static fn($call)=>['type'=>$call['name'],'call_id'=>$call['id']],$answer['calls']);
            if ($outputFailure !== null) {
                $decisions = [['type'=>'output_limit']];
            } elseif (!$decisions) {
                $terminal = ($answer['completed'] ?? true) ? ($acted || $missionResult ? 'finish' : 'no_action') : 'unknown';
                $decisions[] = match (true) {
                    !$reply => ['type'=>$terminal],
                    $onFlashcard => ['type'=>'reply_flashcard','flashcard_id'=>$job['flashcard_id']],
                    default => ['type'=>$onTelegram ? 'reply_telegram' : 'reply_room','room_id'=>$job['room']],
                };
            }
            $stillActive = $this->store->change(static function (&$s) use ($usageId,$cfg,$answer,$agent,$decisions,$job,$room,$measurement,$outputFailure) {
                Budget::settle($s,$usageId,$cfg,$answer['counts']);
                $s['usage'][$usageId]['decisions'] = $decisions;
                if ($outputFailure !== null) {
                    $s['usage'][$usageId]['error'] = $outputFailure->getMessage();
                }
                if ($cfg['provider'] !== 'local' && $s['usage'][$usageId]['status'] === 'recorded') {
                    $input = $s['usage'][$usageId]['input'];
                    $measurement['input_reported'] = $input;
                    $measurement['remaining_estimate'] = max(0,$cfg['context']-$input-$cfg['output']);
                    self::saveContext($s,$agent,$room,$measurement);
                }
                return Workspace::jobIsActive($s,$job);
            });
            if (!$stillActive) {
                return;
            }
            if ($outputFailure !== null) {
                throw $outputFailure;
            }
            array_push($history,...$answer['items']);
            if (!$answer['calls']) {
                if ($missionAgent && !$askedMaster) {
                    if (!$missionResult) {
                        throw new RuntimeException('La mission s’est terminée sans résultat.');
                    }
                    $this->tools->invoke($this->store,$agent,'submit_result',
                        ['mission_id'=>$job['mission'],'summary'=>$answer['text']],'IA',['job'=>$id],$job['mission']);
                }
                if ($reply) {
                    $this->store->change(static function (&$s) use ($job,$agent,$answer,$onTelegram,$onFlashcard,$usageId) {
                        if (!Workspace::jobIsActive($s,$job)) {
                            return;
                        }
                        if ($onFlashcard) {
                            FlashcardDiscussion::reply($s,$job,$answer['text']);
                            $s['usage'][$usageId]['decisions'][0]['comment_id'] = $job['message_id'];
                        } else {
                            $s['usage'][$usageId]['decisions'][0]['message_id'] = Workspace::message($s,$onTelegram ? null : $job['room'],$agent,$answer['text']);
                        }
                    });
                }
                return;
            }
            foreach ($answer['calls'] as $call) {
                $acted = $acted || Decisions::isAction($call['name']);
                try {
                    $result = $this->tools->invoke($this->store,$agent,$call['name'],$call['args'],'IA',
                        ['job'=>$id,'model_call'=>$usageId,'call_id'=>$call['id']],$job['mission'],
                        isset($available[$call['name']]) ? null : 'Outil indisponible pour cette conversation.');
                    if ($missionAgent && $call['name'] === 'submit_result') {
                        return;
                    }
                    $askedMaster = $askedMaster || $call['name'] === 'message_agent';
                    if (in_array($call['name'],['send_message','post_to_room'],true)) {
                        $published = $published || ($onTelegram
                            ? ($result['channel'] ?? null) === 'telegram'
                            : $job['room'] !== null && ($result['room'] ?? null) === $job['room']);
                    }
                } catch (\DomainException|\TypeError $e) {
                    $result = ['error'=>$e->getMessage()];
                }
                $output = self::json($result);
                $history[] = $adapter->result($call['id'],$output);
                $completedTools[] = ['name'=>$call['name'],'result'=>$result];
            }
        }
        throw new RuntimeException('Tour interrompu après douze appels successifs.');
    }

    private static function markMission(array &$s, array $job, string $status): void
    {
        $id = $job['mission'] ?? '';
        $mission = $s['missions'][$id] ?? [];
        if (isset($mission['model']) && $mission['status'] === 'open' && $mission['agent'] === $job['agent']) {
            $s['missions'][$id]['status'] = $status;
        }
    }

    public function roomContext(array $s, string $roomId): ?array
    {
        $room = Workspace::activeItem($s['rooms'],$roomId);
        $agent = $room['agent'];
        $assistant = Workspace::activeItem($s['agents'],$agent);
        $model = $assistant['model'];
        try {
            $cfg = $this->catalog->available($model);
        } catch (DomainException) {
            return null;
        }
        $prompt = Prompts::active($s,$agent,'chat');
        $last = $s['room_contexts'][$roomId] ?? null;
        if ($last !== null && $last['model'] === $model && $last['window'] === $cfg['context']
            && $last['output_reserved'] === $cfg['output'] && ($last['prompt_situation'] ?? null) === 'chat'
            && ($last['prompt_version'] ?? null) === $prompt['id']) {
            return $last;
        }

        $available = $this->availableTools($agent,!empty($assistant['mission_agent']),false,false);
        $definitions = array_values($available);
        $system = $prompt['text'];
        $context = $this->context($s, ['agent'=>$agent,'room'=>$roomId,'mission'=>$room['mission'] ?? null,
            'origin'=>'web','kind'=>'user','text'=>''], true);
        $context['outils_déjà_exécutés'] = [];
        $context['tool_cache'] = $this->tools->statusCache($s,$agent,$available);
        $history = self::fitConversationHistory($context,$system,[['role'=>'user','content'=>'']],$definitions,$cfg);
        return self::measure($model,$cfg,$system,$history,$definitions)
            + ['preview'=>true,'prompt_version'=>$prompt['id'],'prompt_situation'=>'chat'];
    }

    private function availableTools(string $agent, bool $missionAgent, bool $onTelegram, bool $privateThread, bool $onFlashcard = false): array
    {
        $available = $this->tools->definitions($agent,$missionAgent,$onTelegram);
        if ($onFlashcard) {
            return array_intersect_key($available,array_flip(['get_context','get_project','get_lesson','get_flashcard_stats',
                'search_web','update_flashcard','delete_flashcard']));
        }
        if ($onTelegram) {
            unset($available['post_to_room'], $available['get_room_history']);
        }
        if ($privateThread) {
            unset($available['post_to_room'], $available['send_message']);
        }
        return $available;
    }

    private static function fitConversationHistory(array $context, string $system, array $history, array $definitions, array $cfg): array
    {
        $messages = $context['recent_messages'];
        $cache = $context['tool_cache'] ?? [];
        if ($cache !== []) {
            $context['tool_cache'] = [];
        }
        $context['recent_messages'] = [];
        $context['room_history_omitted'] = count($messages);
        $history[0]['content'] = self::json($context);
        $remaining = 3*($cfg['context']-$cfg['output']) - strlen(self::json([$system,$history,$definitions]));
        if ($cache !== []) {
            $context['tool_cache'] = self::fitToolCache($cache,min(Tools::CACHE_BYTES,max(0,intdiv($remaining,4))));
            $remaining -= strlen(self::json(self::json($context['tool_cache'])))-4;
        }
        $start = count($messages);
        while ($start > 0) {
            // The context is itself a JSON string inside the request history, so count its escaped size.
            $size = strlen(self::json(self::json($messages[$start-1])))-2 + ($start < count($messages) ? 1 : 0);
            if ($size > $remaining) {
                break;
            }
            --$start;
            $remaining -= $size;
        }
        $context['recent_messages'] = array_slice($messages,$start);
        $context['room_history_omitted'] = $start;
        $history[0]['content'] = self::json($context);
        return $history;
    }

    private static function fitToolCache(array $entries, int $remaining): array
    {
        $cache = [];
        foreach ($entries as $entry) {
            $separator = $cache === [] ? 0 : 1;
            $size = strlen(self::json(self::json($entry)))-2+$separator;
            if ($size > $remaining && array_key_exists('result',$entry)) {
                unset($entry['result']);
                $entry['result_omitted'] = true;
                $size = strlen(self::json(self::json($entry)))-2+$separator;
            }
            if ($size <= $remaining) {
                $cache[] = $entry;
                $remaining -= $size;
            }
        }
        return $cache;
    }

    private static function measure(string $model, array $cfg, string $system, array $history, array $definitions): array
    {
        $input = (int)ceil(strlen(self::json([$system,$history,$definitions]))/3);
        return ['model'=>$model,'window'=>$cfg['context'],'input_estimate'=>$input,'output_reserved'=>$cfg['output'],
            'remaining_estimate'=>max(0,$cfg['context']-$input-$cfg['output'])];
    }

    private static function saveContext(array &$s, string $agent, ?string $room, array $measurement): void
    {
        $s['contexts'][$agent] = $measurement;
        if ($room !== null) {
            $s['room_contexts'][$room] = $measurement;
        }
    }

    private function context(array $s, array $job, bool $useConversationHistory): array
    {
        $agent = $job['agent'];
        if (isset($job['flashcard_id'])) {
            return ['trigger'=>$job['kind'],'agent_id'=>$agent,'channel'=>$job['origin'],'message'=>$job['text']]
                + FlashcardDiscussion::context($s,$job);
        }
        $onTelegram = ($job['origin'] ?? null) === 'telegram';
        $room = $onTelegram ? null : ($job['room'] ?? ($agent !== 'master' ? ($job['tutor_room'] ?? null) : null));
        $rooms = Workspace::active($s['rooms']);
        $recent = $onTelegram ? Workspace::telegramMessages($s)
            : array_filter($s['messages'], static fn($m) =>
                $m['channel'] === 'web' && ($rooms[$m['room']]['agent'] ?? '') === $agent);
        if ($useConversationHistory) {
            foreach ($recent as $messageId=>&$message) {
                $message['id'] = (string) $messageId;
            }
            unset($message);
        }
        $mission = isset($job['mission']) ? $s['missions'][$job['mission']] : null;
        if ($mission) {
            if ($agent === 'master') {
                $mission = array_intersect_key($mission,array_flip(['agent','project','room','status']));
            } else {
                unset($mission['model_reason']);
                $mission['thread'] = array_slice($mission['thread'],-6);
            }
        }
        $threadRoom = $job['tutor_room'] ?? ($agent !== 'master' ? $room : null);
        $thread = null;
        if ($threadRoom !== null && isset($s['tutor_threads'][$threadRoom],$rooms[$threadRoom])) {
            $source = $rooms[$threadRoom];
            $tutor = $source['agent'];
            $messages = array_slice(array_values($s['tutor_threads'][$threadRoom]),-6);
            $thread = ['room_id'=>$threadRoom,'room_name'=>$source['name'],'tutor_id'=>$tutor,
                'tutor_name'=>$s['agents'][$tutor]['name'],'project'=>$source['project'] ?? null,
                'messages'=>array_map(static function (array $message): array {
                    $message['text'] = mb_strimwidth($message['text'],0,1600,'…');
                    return $message;
                },$messages)];
        }
        $sessions = Workspace::projectRows($s,'sessions');
        if ($agent !== 'master') {
            $sessions = array_filter($sessions,static fn($session)=>$session['project'] === ($mission['project'] ?? $thread['project'] ?? null));
        }
        $budget = Budget::summary($s,$agent);
        return ['trigger'=>$job['kind'],'now'=>date(DATE_ATOM),'agent_id'=>$agent,'channel'=>$job['origin'] ?? null,'room_id'=>$room,
            'room_project'=>$rooms[$room]['project'] ?? null,'mission_id'=>$job['mission'],'mission'=>$mission,
            'profile'=>$s['profile'],'message'=>$job['text'],
            'recent_messages'=>$useConversationHistory ? array_values($recent) : array_slice(array_values($recent),-10),
            'projects'=>array_map(static fn($p)=>$p['title'],Workspace::active($s['projects'])),
            'assistants'=>$agent === 'master' ? Workspace::assistants($s) : [],'agenda'=>array_slice(Agenda::withProposals($s),0,24),
            'recent_sessions'=>array_slice(array_values($sessions),-4),
            'recent_results'=>$agent === 'master' ? array_slice(array_map(static fn($m)=>mb_substr($m['result'],0,800),
                array_filter(Workspace::activeMissions($s),static fn($m)=>isset($m['result']))),-5,null,true) : [],
            'budget'=>array_intersect_key($budget,array_flip(['available','cap','unit','end']))]
            + ($thread === null ? [] : ['tutor_thread'=>$thread]);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
}
