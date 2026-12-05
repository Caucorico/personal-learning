<?php
declare(strict_types=1);

namespace Atelier\Application;

use DateTimeImmutable;
use DomainException;

final class Agenda
{
    public static function time(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new DomainException('Date locale attendue au format AAAA-MM-JJTHH:MM.');
        }
        return $value;
    }

    public static function save(array &$s, array $a): string
    {
        $id = $a['id'] ?? Workspace::id();
        if (isset($a['id'])) {
            Workspace::item($s['agenda'],$id);
        }
        $project = $a['project'] ?? null;
        if ($project) {
            Workspace::item($s['projects'],$project);
        }
        $repeat = $a['repeat'] ?? 'once';
        if (!in_array($repeat,['once','daily','weekly'],true)) {
            throw new DomainException('Récurrence inconnue.');
        }
        $s['agenda'][$id] = ['title'=>Workspace::text($a['title'],180),'start'=>self::time($a['start']),
            'repeat'=>$repeat,'project'=>$project,'exceptions'=>$s['agenda'][$id]['exceptions'] ?? []];
        return $id;
    }

    public static function upcoming(array $agenda, ?DateTimeImmutable $day = null): array
    {
        $day = ($day ?? new DateTimeImmutable('today'))->setTime(0,0);
        $end = $day->modify('+14 days');
        $rows = [];
        foreach ($agenda as $id=>$slot) {
            $first = new DateTimeImmutable($slot['start']);
            for ($date=$day; $date < $end; $date=$date->modify('+1 day')) {
                $occurrence = $date->format('Y-m-d').'T'.$first->format('H:i');
                if ($occurrence < $slot['start'] || isset($slot['exceptions'][$occurrence])) {
                    continue;
                }
                $matches = match ($slot['repeat']) {
                    'daily'=>true, 'weekly'=>$date->format('N') === $first->format('N'), default=>$occurrence === $slot['start'],
                };
                if ($matches) {
                    $rows[] = ['id'=>$id,'title'=>$slot['title'],'start'=>$occurrence,'original'=>$occurrence,'repeat'=>$slot['repeat']];
                }
            }
            foreach ($slot['exceptions'] as $original=>$replacement) {
                if ($replacement >= $day->format('Y-m-d') && $replacement < $end->format('Y-m-d')) {
                    $rows[] = ['id'=>$id,'title'=>$slot['title'],'start'=>$replacement,'original'=>$original,'repeat'=>$slot['repeat']];
                }
            }
        }
        usort($rows,static fn($a,$b)=>strcmp($a['start'],$b['start']));
        return $rows;
    }

    public static function withProposals(array $state): array
    {
        $rows = self::upcoming($state['agenda']);
        foreach ($rows as &$slot) {
            $slot['proposal'] = $state['proposals'][$slot['id']][$slot['start']] ?? null;
        }
        return $rows;
    }
}
