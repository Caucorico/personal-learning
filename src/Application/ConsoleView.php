<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class ConsoleView
{
    public function __construct(private Catalog $catalog, private Tools $tools) {}

    /** Only publications are returned to the browser. Mission threads and model requests stay internal. */
    public function snapshot(array $s): array
    {
        $agentRows = [];
        foreach ($s['agents'] as $id=>$a) {
            $agentRows[$id] = array_intersect_key($a,array_flip(['name','role','model']));
        }
        return ['agents'=>(object)$agentRows,'projects'=>(object)$s['projects'],'rooms'=>(object)$s['rooms'],
            'sessions'=>array_values($s['sessions']),'progress'=>(object)Workspace::progress($s['sessions']),
            'messages'=>array_values(array_filter($s['messages'], static fn($m)=>$m['channel'] === 'web')),
            'settings'=>$s['settings'],'profile'=>(object)$s['profile'],'models'=>(object)$this->catalog->models,
            'agenda'=>Agenda::upcoming($s['agenda']),'events'=>array_slice(array_reverse($s['events']),0,200),
            'budget'=>Budget::summary($s,'master'),'context'=>$s['contexts']['master'] ?? null,
            'holds'=>$this->holds($s),'documents'=>(object)array_map(static fn($w)=>array_intersect_key($w,array_flip(['title','project','agent'])),$s['works'] ?? []),
            'timezone'=>date_default_timezone_get(),'now'=>date(DATE_ATOM),
            'queue'=>count(array_filter($s['jobs'],static fn($j)=>in_array($j['status'],['queued','running'],true))),
            'missions'=>array_map(static fn($m)=>array_intersect_key($m,array_flip(['agent','room','status','project'])),$s['missions'])];
    }

    private function holds(array $s): array
    {
        $holds = [];
        foreach ($s['usage'] as $id=>$row) {
            if ($row['status'] === 'held') {
                $row['can_reconcile'] = !empty($row['uncertain']) || ($s['jobs'][$row['job']]['status'] ?? '') === 'interrupted';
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
        foreach ($s['messages'] as $id=>$message) {
            if ($message['channel'] === 'telegram') {
                $messages[] = ['at'=>$message['at'],'author'=>$message['author'],'text'=>$message['text'],
                    'delivery'=>array_keys($deliveries[$id] ?? [])];
            }
        }
        return $messages;
    }

    public function usage(array $s, string $period): array
    {
        $today = new \DateTimeImmutable('today');
        $month = $today->modify('first day of this month');
        [$from,$until] = match ($period) {
            'today'=>[$today,$today->modify('+1 day')],
            'month'=>[$month,$month->modify('+1 month')],
            'previous'=>[$month->modify('-1 month'),$month],
            'all'=>[new \DateTimeImmutable('1970-01-01'),$today->modify('+1 day')],
            default=>throw new DomainException('Période inconnue.'),
        };
        return Budget::summary($s,'master',$from,$until)['by_agent_model'];
    }

    public function act(array &$s, string $action, array $a): mixed
    {
        switch ($action) {
            case 'reconcile':
                Budget::reconcile($s,(string)($a['id'] ?? ''),Catalog::money($a['amount'] ?? ''));
                return true;
            case 'message':
                $key = isset($a['request_id']) ? Workspace::text($a['request_id'],80) : null;
                if ($key !== null && isset($s['received'][$key])) {
                    return $s['received'][$key];
                }
                $id = Workspace::message($s,(string)($a['room'] ?? ''),'user',Workspace::text($a['text'] ?? null,16000));
                if ($key !== null) {
                    $s['received'][$key] = $id;
                }
                return $id;
            case 'agent':
                $model = (string)($a['model'] ?? $s['settings']['default']);
                Workspace::item($this->catalog->models,$model);
                $name = Workspace::text($a['name'] ?? null,80);
                $role = Workspace::text($a['role'] ?? null,2000);
                if (isset($a['id'])) {
                    $id = $a['id'];
                    Workspace::item($s['agents'],$id);
                } else {
                    $id = Workspace::agent($s,$name,$role);
                }
                $s['agents'][$id] = array_merge($s['agents'][$id],compact('name','role','model'));
                return $id;
            case 'settings':
                $model = (string)($a['default'] ?? '');
                Workspace::item($this->catalog->models,$model);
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
                Workspace::item($s['agents'],$agent);
                $id = Workspace::id();
                $s['rooms'][$id] = ['name'=>Workspace::text($a['name'] ?? null,80),'agent'=>$agent,'project'=>null];
                return $id;
            case 'token':
                $id = (string)($a['agent'] ?? '');
                Workspace::item($s['agents'],$id);
                $token = bin2hex(random_bytes(32));
                $s['agent_tokens'][$id] = hash('sha256',$token);
                return $token;
            case 'wake':
                Workspace::wake($s,time());
                return true;
            case 'project':
            case 'session':
            case 'slot':
            case 'postpone':
            case 'preference':
                $tool = ['project'=>'save_project','session'=>'record_session','slot'=>'set_slot','postpone'=>'postpone_slot','preference'=>'set_preference'][$action];
                return $this->tools->run($s,'master',$tool,$a);
        }
        throw new DomainException('Action inconnue.');
    }
}
