<?php
declare(strict_types=1);

namespace Atelier\Application;

use DateTimeImmutable;
use DomainException;

final class DecisionTimeline
{
    private const UNITS = ['minute','hour','day','week','month'];
    private const SECONDS = ['minute'=>60,'hour'=>3600];
    private const MAX_BUCKETS = 2000;
    private const AUTO_BUCKETS = 120;

    public static function forRange(array $s, array $query): array
    {
        $from = self::parseDate($query['from'] ?? null);
        $until = self::parseDate($query['until'] ?? null);
        if ($from >= $until) {
            throw new DomainException('La fin doit être postérieure au début.');
        }
        $unit = $query['unit'] ?? 'auto';
        if ($unit === 'auto') {
            $unit = self::automaticUnit($from,$until);
        } elseif (!in_array($unit,self::UNITS,true)) {
            throw new DomainException('Unité de temps inconnue.');
        }

        $starts = self::bucketStarts($from,$until,$unit,self::MAX_BUCKETS);
        if (count($starts) > self::MAX_BUCKETS) {
            throw new DomainException('Cette période contient trop de points pour cette unité. Choisis une unité plus large ou une période plus courte.');
        }
        $timestamps = array_map(static fn(DateTimeImmutable $start)=>$start->getTimestamp(),$starts);
        $buckets = array_map(static fn(DateTimeImmutable $start)=>$start->format(DATE_ATOM),$starts);
        $decisions = Decisions::byCall($s);
        $series = [];
        foreach ($s['usage'] as $call=>$usage) {
            $at = new DateTimeImmutable($usage['at']);
            if ($at < $from || $at >= $until) {
                continue;
            }
            $id = Decisions::category($decisions[$call] ?? []);
            $series[$id] ??= ['id'=>$id,'label'=>Decisions::label($id),'total'=>0,'counts'=>array_fill(0,count($starts),0)];
            ++$series[$id]['total'];
            ++$series[$id]['counts'][self::bucketIndex($timestamps,$at->getTimestamp())];
        }
        usort($series,static fn($a,$b)=>$b['total'] <=> $a['total'] ?: strcmp($a['label'],$b['label']));
        return compact('unit','buckets','series');
    }

    private static function parseDate(mixed $value): DateTimeImmutable
    {
        $date = is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D',$value)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value) : false;
        if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
            throw new DomainException('Renseigne des dates et heures valides dans le fuseau de l’atelier.');
        }
        return $date;
    }

    private static function automaticUnit(DateTimeImmutable $from, DateTimeImmutable $until): string
    {
        foreach (self::UNITS as $unit) {
            if (count(self::bucketStarts($from,$until,$unit,self::AUTO_BUCKETS)) <= self::AUTO_BUCKETS) {
                return $unit;
            }
        }
        return 'month';
    }

    private static function bucketStarts(DateTimeImmutable $from, DateTimeImmutable $until, string $unit, int $limit): array
    {
        $seconds = self::SECONDS[$unit] ?? null;
        if ($seconds !== null) {
            $timestamp = $from->getTimestamp();
            $localSeconds = ($timestamp+$from->getOffset()) % $seconds;
            $start = $from->setTimestamp($timestamp-(($localSeconds+$seconds) % $seconds));
        } else {
            $start = match ($unit) {
                'week'=>$from->modify('monday this week'),
                'month'=>$from->modify('first day of this month'),
                default=>$from,
            };
            $start = $start->setTime(0,0);
        }
        $starts = [];
        while ($start < $until && count($starts) <= $limit) {
            $starts[] = $start;
            $start = $seconds === null ? $start->modify('+1 '.$unit)->setTime(0,0) : $start->setTimestamp($start->getTimestamp()+$seconds);
        }
        return $starts;
    }

    private static function bucketIndex(array $starts, int $timestamp): int
    {
        $left = 0;
        $right = count($starts)-1;
        while ($left < $right) {
            $middle = intdiv($left+$right+1,2);
            if ($starts[$middle] <= $timestamp) {
                $left = $middle;
            } else {
                $right = $middle-1;
            }
        }
        return $left;
    }
}
