<?php
declare(strict_types=1);

namespace Atelier\Application;

use Atelier\Port\StateStore;
use DomainException;

final class ConsoleView
{
    private const ACTION_TOOLS = ['project'=>'save_project','session'=>'record_session','slot'=>'set_slot','postpone'=>'postpone_slot',
        'edit_slot'=>'edit_slot','delete_slot'=>'delete_slot','preference'=>'set_preference','delete_project'=>'delete_project','delete_room'=>'delete_room',
        'delete_agent'=>'delete_agent','task'=>'save_task','delete_task'=>'delete_task','update_flashcard'=>'update_flashcard',
        'save_flashcard_chain'=>'save_flashcard_chain','delete_flashcard_chain'=>'delete_flashcard_chain'];

    public function __construct(private Catalog $catalog, private Tools $tools) {}

    /** Return room messages and their user-facing errors. Mission threads and model requests stay internal. */
    public function snapshot(array $s, int $eventLimit = 200): array
    {
        $agentRows = [];
        foreach (Workspace::assistants($s) as $id=>$a) {
            $agentRows[$id] = array_intersect_key($a,array_flip(['name','role','model']));
        }
        $missionAgents = array_filter($s['agents'], static fn(array $agent): bool => !empty($agent['mission_agent']));
        $rooms = Workspace::active($s['rooms']);
        $sessions = Workspace::projectRows($s,'sessions');
        $messages = array_filter($s['messages'], static fn($m)=>$m['channel'] === 'web' && isset($rooms[$m['room']]));
        return ['agents'=>(object)$agentRows,'mission_agents'=>(object)array_map(static fn(array $agent): string => $agent['name'], $missionAgents),
            'projects'=>(object)Workspace::active($s['projects']),'rooms'=>(object)$rooms,
            'tasks'=>(object)Workspace::active($s['tasks'] ?? []),
            'sessions'=>array_values($sessions),'progress'=>(object)Workspace::progress($sessions),
            'messages'=>array_values(self::withResponseErrors($s,$messages)),
            'settings'=>$s['settings'],'profile'=>(object)$s['profile'],'models'=>(object)$this->catalog->models(),
            'agenda'=>Agenda::upcoming($s['agenda']),'events'=>array_reverse(array_slice($s['events'],-$eventLimit)),
            'eventCount'=>count($s['events']),
            'budget'=>Budget::summary($s,'master'),'context'=>$s['contexts']['master'] ?? null,
            'holds'=>$this->holds($s),'documents'=>(object)array_map(static fn($w)=>array_intersect_key($w,array_flip(['title','project','agent'])),Workspace::projectRows($s,'works')),
            'timezone'=>date_default_timezone_get(),'now'=>date(DATE_ATOM),
            'queue'=>count(array_filter($s['jobs'],static fn($j)=>in_array($j['status'],['queued','running'],true) && Workspace::jobIsActive($s,$j))),
            'missions'=>array_map(static fn($m)=>array_intersect_key($m,array_flip(isset($m['model'])
                ? ['agent','room','status','project','model','prompt','model_reason'] : ['agent','room','status','project'])),Workspace::activeMissions($s))];
    }

    private function holds(array $s): array
    {
        $holds = [];
        foreach ($s['usage'] as $id=>$row) {
            if (Budget::isInFlight($s,$row)) {
                $holds[] = ['id'=>$id]+$row;
            }
        }
        return $holds;
    }

    public function telegramMessages(array $s): array
    {
        $deliveries = [];
        foreach ($s['outbox'] as $key=>$part) {
            [$id] = explode('-', $key, 2);
            $deliveries[$id][$part['status']] = true;
        }
        $messages = [];
        $published = Workspace::telegramMessages($s);
        foreach (self::withResponseErrors($s,$published) as $id=>$message) {
            $messages[] = ['at'=>$message['at'],'author'=>$message['author'],'text'=>$message['text'],
                'delivery'=>array_keys($deliveries[$id] ?? [])] + array_intersect_key($message,['response_error'=>true]);
        }
        return $messages;
    }

    private static function withResponseErrors(array $s, array $messages): array
    {
        foreach ($s['jobs'] as $job) {
            if (isset($job['response_error'],$job['message_id'],$messages[$job['message_id']])) {
                $messages[$job['message_id']]['response_error'] = $job['response_error'];
            }
        }
        return $messages;
    }

    public function usage(array $s, string $period): array
    {
        [$from,$until] = $this->usagePeriod($period);
        return Budget::summary($s,'master',$from,$until)['by_agent_model'];
    }

    public function usageStatistics(array $s, string $period): array
    {
        [$from,$until] = $this->usagePeriod($period);
        return Budget::usageByTrigger($s,$from,$until);
    }

    public function decisionStatistics(array $s, string $period): array
    {
        [$from,$until] = $this->usagePeriod($period);
        return Budget::usageByDecision($s,$from,$until);
    }

    private function usagePeriod(string $period): array
    {
        $today = new \DateTimeImmutable('today');
        $month = $today->modify('first day of this month');
        return match ($period) {
            'budget'=>[null,null],
            'today'=>[$today,$today->modify('+1 day')],
            'month'=>[$month,$month->modify('+1 month')],
            'previous'=>[$month->modify('-1 month'),$month],
            'all'=>[new \DateTimeImmutable('1970-01-01'),$today->modify('+1 day')],
            default=>throw new DomainException('Période inconnue.'),
        };
    }

    public function events(array $s, array $query): array
    {
        $filters = ['kind'=>'', 'agent'=>'', 'q'=>'', 'model_call'=>'', 'job'=>''];
        foreach ($filters as $key=>$default) {
            $value = $query[$key] ?? $default;
            if (!is_string($value) || mb_strlen($value) > 250) {
                throw new DomainException('Filtre de journal invalide.');
            }
            $filters[$key] = trim($value);
        }
        $latest = count($s['events']);
        $until = filter_var($query['until'] ?? $latest, FILTER_VALIDATE_INT);
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1 || $until === false || $until < 0) {
            throw new DomainException('Pagination du journal invalide.');
        }
        // Events are append-only. Keep page boundaries fixed while browsing older entries.
        $until = min($until,$latest);
        $decisions = Decisions::byCall($s);
        $matches = $kinds = [];
        for ($i=$until-1; $i>=0; --$i) {
            $event = $s['events'][$i];
            $kinds[$event['kind']] = true;
            if (($filters['kind'] !== '' && $event['kind'] !== $filters['kind'])
                || ($filters['agent'] !== '' && $event['agent'] !== $filters['agent'])
                || ($filters['job'] !== '' && (string) ($event['details']['job'] ?? '') !== $filters['job'])
                || ($filters['model_call'] !== '' && ($event['details']['model_call'] ?? '') !== $filters['model_call'])) {
                continue;
            }
            if ($filters['q'] !== '') {
                $text = $event['text']."\n".implode("\n", $event['details'] ?? []);
                $text .= "\n".implode("\n", $s['toolTraces'][$i+1] ?? []);
                $text .= "\n".($s['usage'][$event['details']['model_call'] ?? '']['error'] ?? '');
                if ($event['kind'] === 'ia') {
                    foreach ($decisions[$event['details']['model_call'] ?? ''] ?? [] as $decision) {
                        $text .= "\n".Decisions::describe($s,$decision)['label'];
                    }
                }
                if (mb_stripos($text,$filters['q']) === false) {
                    continue;
                }
            }
            $matches[] = $i;
        }
        $total = count($matches);
        $size = 15;
        $pages = max(1,(int)ceil($total/$size));
        $page = min($page,$pages);
        $items = [];
        foreach (array_slice($matches,($page-1)*$size,$size) as $index) {
            $event = $s['events'][$index];
            $details = $event['details'] ?? [];
            if (isset($details['job'])) {
                $details['job'] = (string) $details['job'];
            }
            $job = $s['jobs'][$details['job'] ?? ''] ?? null;
            if ($job !== null) {
                $details += ['trigger'=>$job['kind'],'channel'=>$job['origin'] ?? null];
                if (isset($details['prompt_version'])) {
                    $details['prompt_situation'] ??= Prompts::situation($job);
                }
            }
            $tool = $details['tool'] ?? (in_array($event['kind'],['outil','mcp'],true) ? $event['text'] : null);
            if ($tool !== null) {
                $details += ['tool'=>$tool,'description'=>Tools::description($tool)];
                $event['has_trace'] = isset($s['toolTraces'][$index+1]);
            } elseif ($event['kind'] === 'ia') {
                $event['decisions'] = array_map(static fn($decision)=>Decisions::describe($s,$decision),
                    $decisions[$details['model_call'] ?? ''] ?? []);
                $event['has_trace'] = !empty($details['model_trace']) || $event['decisions'] !== [];
            } elseif (isset($details['job']) && in_array($event['kind'],['fin','interruption','erreur'],true)
                && (!isset($details['model_calls'],$details['unpriced_calls']) || $details['unpriced_calls'] > 0)) {
                $totals = Budget::executionTotals($s,$details['job']);
                $details['job_cost'] = $totals['job_cost'];
                $details['unpriced_calls'] = $totals['unpriced_calls'];
                $details += $totals;
            }
            $usage = $s['usage'][$details['model_call'] ?? ''] ?? null;
            if ($usage !== null) {
                $details['model'] = $usage['model'];
                $details['input_tokens'] = $usage['input'] ?? null;
                $details['output_tokens'] = $usage['output'] ?? null;
                if ($event['kind'] === 'ia') {
                    $details['cost'] = $usage['cost'] ?? null;
                    $details['reconciled'] = !empty($usage['reconciled']);
                    $details['outcome'] = match (true) {
                        isset($usage['error']) => 'Échec',
                        $usage['status'] === 'recorded', $usage['status'] === 'unmeasured', !empty($usage['uncertain']) => 'Terminé',
                        Budget::isInFlight($s,$usage) => 'En cours',
                        default => 'Sans confirmation',
                    };
                    if (isset($usage['error'])) {
                        $details['error'] = $usage['error'];
                    }
                }
            }
            $items[] = ['id'=>$index+1,'details'=>$details] + $event;
        }
        $kinds = array_keys($kinds);
        sort($kinds);
        return compact('items','total','page','pages','until','latest','kinds');
    }

    public function eventTrace(StateStore $store, int $id): ?array
    {
        $s = $store->read();
        $event = $s['events'][$id-1] ?? null;
        if ($event === null) {
            return null;
        }
        if ($event['kind'] === 'ia') {
            $call = $event['details']['model_call'] ?? '';
            $items = Decisions::byCall($s)[$call] ?? [];
            $hasModelTrace = !empty($event['details']['model_trace']);
            if (!$hasModelTrace && !$items) {
                return null;
            }
            $usage = $s['usage'][$call];
            $waiting = Budget::isInFlight($s,$usage);
            foreach ($items as $item) {
                $waiting = $waiting || (isset($item['call_id']) && !isset($item['tool_event']))
                    || (array_key_exists('room_id',$item) && !isset($item['message_id']))
                    || ($item['type'] === 'reply_flashcard' && !isset($item['comment_id']));
            }
            $pending = $waiting && ($s['jobs'][$usage['job']]['status'] ?? '') === 'running';
            $decisions = array_map(static fn($decision)=>Decisions::describe($s,$decision,true),$items);
            $bodies = $hasModelTrace ? $store->modelBodies($call) : ['request'=>null,'response'=>null];
            return $bodies+['kind'=>'ia','pending'=>$pending,'error'=>$usage['error'] ?? null,'decisions'=>$decisions];
        }
        $trace = $s['toolTraces'][$id] ?? null;
        return $trace === null ? null : [
            'arguments'=>json_decode($trace['arguments'],false,512,JSON_THROW_ON_ERROR),
            'response'=>json_decode($trace['response'],false,512,JSON_THROW_ON_ERROR),
        ];
    }

    public function submitAction(StateStore $store, string $action, array $args): mixed
    {
        if (isset(self::ACTION_TOOLS[$action])) {
            return $this->tools->invoke($store,'master',self::ACTION_TOOLS[$action],$args,'Interface web');
        }
        return $store->change(fn(&$s)=>$this->act($s,$action,$args));
    }

    public function act(array &$s, string $action, array $a): mixed
    {
        if (isset(self::ACTION_TOOLS[$action])) {
            return $this->tools->run($s,'master',self::ACTION_TOOLS[$action],$a);
        }
        switch ($action) {
            case 'review_flashcard':
                return Flashcards::review($s,$a,time());
            case 'comment_flashcard':
                return FlashcardDiscussion::send($s,$a);
            case 'save_prompt':
                return Prompts::save($s,$a['agent'] ?? '',$a['situation'] ?? '',$a['text'] ?? null);
            case 'activate_prompt':
                return Prompts::activate($s,$a['agent'] ?? '',$a['situation'] ?? '',$a['id'] ?? null);
            case 'message':
                $room = (string)($a['room'] ?? '');
                Workspace::activeItem($s['rooms'],$room);
                $key = isset($a['request_id']) ? Workspace::text($a['request_id'],80) : null;
                if ($key !== null && isset($s['received'][$key])) {
                    return $s['received'][$key];
                }
                $id = Workspace::message($s,$room,'user',Workspace::text($a['text'] ?? null,16000));
                if ($key !== null) {
                    $s['received'][$key] = $id;
                }
                return $id;
            case 'agent':
                $model = (string)($a['model'] ?? $s['settings']['default']);
                $name = Workspace::text($a['name'] ?? null,80);
                $role = Workspace::text($a['role'] ?? null,2000);
                $id = $a['id'] ?? null;
                $existing = $id === null ? null : Workspace::item(Workspace::assistants($s),$id);
                if (($existing['model'] ?? null) !== $model) {
                    $this->catalog->available($model);
                }
                $id ??= Workspace::agent($s,$name,$role);
                $s['agents'][$id] = array_merge($s['agents'][$id],compact('name','role','model'));
                return $id;
            case 'settings':
                $model = (string)($a['default'] ?? '');
                if ($s['settings']['default'] !== $model) {
                    $this->catalog->available($model);
                }
                $cap = Catalog::money($a['cap'] ?? '');
                $period = $a['period'] ?? '';
                if (!in_array($period,['day','month'],true)) {
                    throw new DomainException('Période inconnue.');
                }
                $s['settings'] = ['default'=>$model,'cap'=>$cap,'period'=>$period];
                Workspace::event($s,'réglage','Réglages de budget et de modèle enregistrés');
                return true;
            case 'room':
                $agent = (string)($a['agent'] ?? '');
                Workspace::item(Workspace::assistants($s),$agent);
                $id = Workspace::id();
                $s['rooms'][$id] = ['name'=>Workspace::text($a['name'] ?? null,80),'agent'=>$agent,'project'=>null];
                return $id;
            case 'token':
                $id = (string)($a['agent'] ?? '');
                Workspace::item(Workspace::assistants($s),$id);
                $token = bin2hex(random_bytes(32));
                $s['agent_tokens'][$id] = hash('sha256',$token);
                return $token;
            case 'wake':
                Workspace::wake($s,time());
                return true;
        }
        throw new DomainException('Action inconnue.');
    }
}
