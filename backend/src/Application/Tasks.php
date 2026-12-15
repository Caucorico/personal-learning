<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class Tasks
{
    public static function save(array &$s, array $a): array
    {
        $id = $a['id'] ?? Workspace::id();
        $task = isset($a['id'])
            ? Workspace::activeItem($s['tasks'] ?? [],$id)
            : ['status'=>'todo','notes'=>'','due_date'=>null,'project'=>null];
        unset($a['id']);
        $task = array_replace($task,$a);
        if (!isset($task['title'])) {
            throw new DomainException('Le titre de la tâche est obligatoire.');
        }
        if (!in_array($task['status'],['todo','done'],true)) {
            throw new DomainException('État de tâche inconnu.');
        }
        $task['due_date'] = $task['due_date'] === '' ? null : $task['due_date'];
        if ($task['due_date'] !== null
            && (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$task['due_date'],$date)
                || !checkdate((int)$date[2],(int)$date[3],(int)$date[1]))) {
            throw new DomainException('Échéance invalide. Saisis une date au format AAAA-MM-JJ.');
        }
        $task['project'] = $task['project'] === '' ? null : $task['project'];
        $s['tasks'][$id] = $task;
        return ['task'=>$id];
    }

    public static function delete(array &$s, string $id): array
    {
        $task = Workspace::item($s['tasks'] ?? [],$id);
        $at = $task['deleted_at'] ?? date(DATE_ATOM);
        $s['tasks'][$id]['deleted_at'] = $at;
        return ['id'=>$id,'deleted_at'=>$at];
    }
}
