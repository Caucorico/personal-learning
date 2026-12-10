<?php
declare(strict_types=1);

namespace Atelier\Application;

use Atelier\Port\Program;
use Atelier\Port\StateStore;
use DomainException;
use Throwable;

final class Tools
{
    // Each definition contains the description, required arguments and optional arguments.
    private const DEFINITIONS = [
        'get_context'=>['Consulter les projets, préférences et assistants.',[],[]],
        'get_usage'=>['Consulter les tokens, dépenses, réservations et budget restant.',[],[]],
        'get_schedule'=>['Lire les occurrences des deux prochaines semaines avec leur début, leur durée en minutes, leur fin et, dans project, l’identifiant du projet associé si renseigné.',[],[]],
        'list_rooms'=>['Lire les salons disponibles.',[],[]],
        'get_project'=>['Lire un projet, ses notes, ses leçons et ses dernières séances.',['project'],[]],
        'get_lesson'=>['Lire le contenu et les consignes spécifiques de la leçon.',['project','lesson'],[]],
        'get_progress'=>['Lire les états des leçons et le dernier bilan du projet.',['project'],[]],
        'search_memory'=>['Chercher dans les projets et les bilans de séances.',['query'],[]],
        'save_work'=>['Enregistrer un document de mission et obtenir une référence à transmettre au Master.',['mission_id','title','content'],['sources']],
        'read_work'=>['Consulter un document de mission à partir de sa référence.',['reference'],[]],
        'post_to_room'=>['Publier le texte choisi dans le salon. Une proposition de créneau peut référencer slot_id et occurrence (date start de get_schedule).',['room_id','text'],['slot_id','occurrence']],
        'message_agent'=>['Transmettre un message interne à l’autre participant de la mission.',['mission_id','text'],[]],
        'submit_result'=>['Remettre au Master le bilan et les références de sa mission.',['mission_id','summary'],['references']],
        'record_session'=>['Inscrire le travail réalisé, les difficultés et les pistes suivantes.',['project','summary'],['lesson','status']],
        'create_agent'=>['Créer un assistant nommé avec le modèle par défaut.',['name','role'],[]],
        'delegate_task'=>['Ouvrir une mission et son salon pour un assistant existant.',['agent_id','prompt'],['project','context_refs']],
        'set_preference'=>['Mémoriser une préférence durable exprimée par l’utilisateur.',['key','value'],[]],
        'save_project'=>['Créer ou actualiser un projet. Fournir son id pour le modifier.',['title','goal'],['id','notes']],
        'save_lesson'=>['Ajouter ou actualiser une leçon dans un projet.',['project','title','content'],['id']],
        'set_slot'=>['Planifier un créneau à venir en heure locale. start au format AAAA-MM-JJTHH:MM, repeat vaut once, daily ou weekly. La durée par défaut à la création est de 30 minutes.',['title','start'],['id','project','repeat','description','color','duration_minutes']],
        'postpone_slot'=>['Reporter une occurrence précise, avec deux dates au format AAAA-MM-JJTHH:MM.',['id','original','start'],[]],
        'edit_slot'=>['Modifier un créneau à venir. original identifie son occurrence d’origine, scope vaut occurrence ou following et color utilise #RRGGBB. La durée est modifiable en minutes.',['id','original','scope'],['title','description','color','start','duration_minutes']],
        'send_message'=>['Mettre le texte choisi en file pour Telegram. Le worker confirme ensuite l’envoi dans Activité. Une proposition de créneau peut référencer slot_id et occurrence.',['text'],['slot_id','occurrence']],
    ];
    private const MASTER_ONLY = ['create_agent','delegate_task','set_preference','save_project','save_lesson','set_slot','postpone_slot','edit_slot','send_message'];

    public function __construct(private Program $program, private bool $telegramEnabled) {}

    public static function description(string $name): ?string
    {
        return self::DEFINITIONS[$name][0] ?? null;
    }

    /** A successful tool mutation and its trace commit together. A failed mutation rolls back. */
    public function invoke(StateStore $store, string $agent, string $name, mixed $arguments, string $source,
        array $context = [], ?string $mission = null, ?string $refusal = null): mixed
    {
        $details = ['tool'=>$name,'description'=>self::description($name),'source'=>$source] + $context;
        $record = static function (array &$s, mixed $response, ?Throwable $error = null) use ($agent,$name,$arguments,$details,$mission,$source): void {
            $kind = $source === 'MCP' ? 'mcp' : 'outil';
            if ($error !== null) {
                $kind = 'erreur';
                $details['error'] = $error->getMessage();
            }
            Workspace::event($s,$kind,$error === null ? $name : 'Échec de l’appel d’outil',$agent,$mission,$details);
            // JSON preserves the tool's types (notably an empty object) across storage reloads.
            $s['toolTraces'][count($s['events'])] = [
                'arguments'=>Engine::json($arguments === [] ? (object)[] : $arguments),
                'response'=>Engine::json($response),
            ];
        };
        try {
            return $store->change(function (&$s) use ($agent,$name,$arguments,$record,$refusal) {
                if ($refusal !== null) {
                    throw new DomainException($refusal);
                }
                $value = $this->run($s,$agent,$name,$arguments);
                $record($s,$value);
                return $value;
            });
        } catch (Throwable $error) {
            $store->change(static function (&$s) use ($record,$error) {
                $record($s,['error'=>$error->getMessage()],$error);
            });
            throw $error;
        }
    }

    public function definitions(string $agent): array
    {
        $tools = [];
        foreach (self::DEFINITIONS as $name=>[$description,$required,$optional]) {
            if (($agent !== 'master' && in_array($name,self::MASTER_ONLY,true)) || ($name === 'send_message' && !$this->telegramEnabled)) {
                continue;
            }
            $properties = [];
            foreach (array_merge($required,$optional) as $key) {
                $properties[$key] = $key === 'duration_minutes'
                    ? ['type'=>'integer','minimum'=>1,'maximum'=>Agenda::MAX_DURATION_MINUTES,'description'=>'Durée du créneau en minutes.']
                    : ['type'=>'string'];
            }
            $tools[$name] = compact('name','description') + ['inputSchema'=>[
                'type'=>'object','properties'=>(object)$properties,'required'=>$required,'additionalProperties'=>false,
            ]];
        }
        return $tools;
    }

    public function run(array &$s, string $agent, string $name, array $a): mixed
    {
        Workspace::item($s['agents'],$agent);
        if (!isset($this->definitions($agent)[$name])) {
            throw new DomainException('Outil indisponible.');
        }
        [, $required, $optional] = self::DEFINITIONS[$name];
        if (array_diff($required,array_keys($a)) || array_diff(array_keys($a),array_merge($required,$optional))) {
            throw new DomainException('Arguments manquants ou inconnus.');
        }
        foreach ($a as $k=>$v) {
            if ($k === 'duration_minutes') {
                continue; // Agenda validates the integer for both creation and editing.
            }
            $a[$k] = $k === 'description' && $v === '' && in_array($name,['set_slot','edit_slot'],true)
                ? '' : Workspace::text($v,24000);
        }
        if (isset($a['project'])) {
            Workspace::item($s['projects'],$a['project']);
        }
        switch ($name) {
            case 'get_context':
                return ['profile'=>$s['profile'],'projects'=>array_map(static fn($p)=>$p['title'],$s['projects']),'agents'=>$s['agents']];
            case 'get_usage':
                $usage = Budget::summary($s,$agent);
                if ($agent !== 'master') {
                    $usage['by_agent_model'] = array_values(array_filter($usage['by_agent_model'],static fn($r)=>$r['agent'] === $agent));
                }
                return $usage;
            case 'get_schedule':
                return Agenda::withProposals($s);
            case 'list_rooms':
                return $s['rooms'];
            case 'get_project':
                $p = $s['projects'][$a['project']];
                $p['documents'] = array_map(static fn($w)=>$w['title'],array_filter($s['works'] ?? [],static fn($w)=>$w['project'] === $a['project']));
                if (isset($p['curriculum'])) {
                    $p['modules'] = $this->program->modules();
                }
                $p['sessions'] = array_slice(array_values(array_filter($s['sessions'],static fn($v)=>$v['project'] === $a['project'])),-20);
                return $p;
            case 'get_lesson':
                return $this->lesson($s,$a['project'],$a['lesson']);
            case 'get_progress':
                return Workspace::progress($s['sessions'])[$a['project']] ?? ['sessions'=>0,'lessons'=>(object)[]];
            case 'save_work':
                $mission = Workspace::item($s['missions'],$a['mission_id']);
                if ($mission['agent'] !== $agent || $mission['status'] !== 'open') {
                    throw new DomainException('Document réservé à l’assistant de la mission active.');
                }
                $reference = Workspace::id();
                $s['works'][$reference] = $a + ['agent'=>$agent,'project'=>$mission['project']];
                return ['reference'=>$reference,'web_path'=>'/#work/'.$reference];
            case 'read_work':
                return Workspace::item($s['works'] ?? [],$a['reference']);
            case 'search_memory':
                $hits = [];
                foreach (['projects','sessions','works'] as $kind) {
                    foreach ($s[$kind] ?? [] as $id=>$row) {
                        if (mb_stripos(json_encode($row,JSON_UNESCAPED_UNICODE),$a['query']) !== false) {
                            $hits[] = ['kind'=>$kind,'id'=>$id,'text'=>mb_substr($row['summary'] ?? ($row['title'].' · '.($row['notes'] ?? '')),0,700)];
                        }
                    }
                }
                return array_slice($hits,-30);
            case 'create_agent':
                return ['agent_id'=>Workspace::agent($s,$a['name'],$a['role'])];
            case 'set_preference':
                $s['profile'][Workspace::text($a['key'],100)] = $a['value'];
                return true;
            case 'save_project':
                $id = $a['id'] ?? Workspace::id();
                $p = isset($a['id']) ? Workspace::item($s['projects'],$id) : [];
                $s['projects'][$id] = array_merge($p,array_intersect_key($a,array_flip(['title','goal','notes'])));
                return ['project'=>$id];
            case 'save_lesson':
                $p = &$s['projects'][$a['project']];
                $id = $a['id'] ?? Workspace::id();
                if (isset($a['id'])) {
                    $this->lesson($s,$a['project'],$id);
                }
                $p['lessons'][$id] = ['title'=>$a['title'],'content'=>$a['content']];
                return ['lesson'=>$id];
            case 'record_session':
                if (isset($a['lesson'])) {
                    $this->lesson($s,$a['project'],$a['lesson']);
                }
                $id = Workspace::id();
                $s['sessions'][$id] = $a + ['agent'=>$agent,'at'=>date(DATE_ATOM)];
                Workspace::event($s,'séance','Bilan de séance enregistré',$agent);
                return ['session'=>$id];
            case 'delegate_task':
                $target = $a['agent_id'];
                $assistant = Workspace::item($s['agents'],$target);
                if ($target === 'master') {
                    throw new DomainException('Choisir un assistant secondaire.');
                }
                $id = Workspace::id();
                $room = 'mission-'.$id;
                $s['missions'][$id] = ['agent'=>$target,'prompt'=>$a['prompt'],'refs'=>$a['context_refs'] ?? '',
                    'project'=>$a['project'] ?? null,'room'=>$room,'status'=>'open','thread'=>[]];
                $s['rooms'][$room] = ['name'=>$assistant['name'].' · '.mb_substr($a['prompt'],0,36),'agent'=>$target,'project'=>$a['project'] ?? null,'mission'=>$id];
                Workspace::queue($s,$target,'mission',$a['prompt'],$room,$id);
                Workspace::event($s,'mission','Mission confiée à '.$assistant['name'],$agent,$id);
                return ['mission_id'=>$id,'room_id'=>$room];
            case 'message_agent':
            case 'submit_result':
                $id = $a['mission_id'];
                $m = Workspace::item($s['missions'],$id);
                if ($m['status'] !== 'open' || !in_array($agent,['master',$m['agent']],true)) {
                    throw new DomainException('Mission indisponible.');
                }
                $text = $a['text'] ?? ($a['summary']."\n".($a['references'] ?? ''));
                if ($name === 'submit_result') {
                    if ($agent === 'master') {
                        throw new DomainException('Le bilan est remis par l’assistant.');
                    }
                    $s['missions'][$id]['status'] = 'done';
                    $s['missions'][$id]['result'] = $text;
                }
                $target = $agent === 'master' ? $m['agent'] : 'master';
                $s['missions'][$id]['thread'][] = ['author'=>$agent,'text'=>$text,'at'=>date(DATE_ATOM)];
                Workspace::queue($s,$target,$name,$text,$target === 'master' ? null : $m['room'],$id);
                Workspace::event($s,'mission',$name === 'submit_result' ? 'Bilan reçu' : 'Échange interne',$agent,$id);
                return true;
            case 'post_to_room':
                $room = Workspace::item($s['rooms'],$a['room_id']);
                if ($agent !== 'master' && $room['agent'] !== $agent) {
                    throw new DomainException('Ce salon appartient à un autre assistant.');
                }
                return $this->publish($s,$agent,$a,$a['room_id']);
            case 'send_message':
                return $this->publish($s,$agent,$a,null);
            case 'set_slot':
                return ['slot'=>Agenda::save($s,$a)];
            case 'postpone_slot':
                Agenda::edit($s,$a + ['scope'=>'occurrence']);
                return true;
            case 'edit_slot':
                return ['slot'=>Agenda::edit($s,$a)];
        }
        throw new DomainException('Outil inconnu.');
    }

    private function publish(array &$s, string $agent, array $args, ?string $room): array
    {
        $slot = $args['slot_id'] ?? null;
        $at = $args['occurrence'] ?? null;
        $series = null;
        if ($slot !== null || $at !== null) {
            if (!$slot || !$at) {
                throw new DomainException('Fournir le créneau et son occurrence ensemble.');
            }
            $schedule = Workspace::item($s['agenda'],$slot);
            $series = $schedule['series'] ?? $slot;
            $at = Agenda::time($at);
            if (isset($s['proposals'][$series][$at])) {
                return $s['proposals'][$series][$at];
            }
            if (!in_array($at,array_column(Agenda::upcoming([$slot=>$schedule],new \DateTimeImmutable($at)),'start'),true)) {
                throw new DomainException('Occurrence absente de l’agenda.');
            }
        }
        $text = Workspace::text($args['text'],$room === null ? 4000 : 24000);
        $id = Workspace::message($s,$room,$agent,$text);
        $result = ['message'=>$id,'at'=>date(DATE_ATOM)];
        $result += $room === null ? ['channel'=>'telegram','status'=>'queued'] : ['room'=>$room];
        if ($series !== null) {
            $s['proposals'][$series][$at] = $result;
            $s['messages'][$id]['slot_id'] = $series;
            $s['messages'][$id]['occurrence'] = $at;
        }
        return $result;
    }

    private function lesson(array $s, string $project, string $lesson): array
    {
        $p = Workspace::item($s['projects'],$project);
        if (isset($p['lessons'][$lesson])) {
            $edited = $p['lessons'][$lesson];
            if (isset($p['curriculum']) && preg_match('/^L\d{3}$/D',$lesson)) {
                $edited['original'] = $this->program->lesson($lesson);
            }
            return $edited;
        }
        if (isset($p['curriculum'])) {
            return $this->program->lesson($lesson);
        }
        throw new DomainException('Leçon inconnue.');
    }
}
