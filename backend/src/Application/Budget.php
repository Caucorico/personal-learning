<?php
declare(strict_types=1);

namespace Atelier\Application;

use DomainException;

final class Budget
{
    private const EMPTY_USAGE = ['calls'=>0,'input'=>0,'output'=>0,'cost'=>0,'unknown_tokens'=>0,'unknown_cost'=>0];

    public static function executionTotals(array $s, string $job): array
    {
        $totals = ['model_calls'=>0,'unmeasured_calls'=>0,'job_input'=>0,'job_output'=>0,
            'job_cost'=>0,'unpriced_calls'=>0];
        foreach ($s['usage'] as $usage) {
            if ((string) $usage['job'] !== $job) {
                continue;
            }
            ++$totals['model_calls'];
            if (isset($usage['input'],$usage['output'])) {
                $totals['job_input'] += $usage['input'];
                $totals['job_output'] += $usage['output'];
            } else {
                ++$totals['unmeasured_calls'];
            }
            if (isset($usage['cost'])) {
                $totals['job_cost'] += $usage['cost'];
            } else {
                ++$totals['unpriced_calls'];
            }
        }
        if ($totals['model_calls'] > 0 && $totals['unpriced_calls'] === $totals['model_calls']) {
            $totals['job_cost'] = null;
        }
        return $totals;
    }

    public static function summary(array $s, string $agent, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $until = null): array
    {
        [$start,$end] = self::periodBounds($s,$from,$until);
        $endDate = $end->format('Y-m-d\TH:i:s');
        $cost = $held = $personal = $input = $output = 0;
        $totals = [];
        foreach ($s['usage'] as $r) {
            // Unresolved reservations survive period changes until their outcome is known.
            if ($r['status'] === 'held') {
                $held += $r['reserved'];
            }
            if ($r['at'] < $start || $r['at'] >= $endDate || $r['status'] !== 'recorded') {
                continue;
            }
            $cost += $r['cost'];
            $key = $r['agent'].'|'.$r['model'];
            $totals[$key] ??= ['agent'=>$r['agent'],'model'=>$r['model'],'input'=>0,'output'=>0,'cost'=>0,'calls'=>0,'unknown_tokens'=>0];
            foreach (['cost','input','output'] as $field) {
                $totals[$key][$field] += $r[$field] ?? 0;
            }
            if (!isset($r['input'],$r['output'])) {
                ++$totals[$key]['unknown_tokens'];
            }
            ++$totals[$key]['calls'];
            if ($r['agent'] === $agent) {
                $personal += $r['cost'];
                $input += $r['input'] ?? 0;
                $output += $r['output'] ?? 0;
            }
        }
        $cap = $s['settings']['cap'];
        return compact('cap','cost','held','personal','input','output','start') + [
            'available'=>max(0,$cap-$cost-$held),'end'=>$end->format(DATE_ATOM),
            'unit'=>'micro-USD','by_agent_model'=>array_values($totals),
        ];
    }

    public static function usageByTrigger(array $s, ?\DateTimeImmutable $from, ?\DateTimeImmutable $until): array
    {
        [$start,$end] = self::periodBounds($s,$from,$until);
        $endDate = $end->format('Y-m-d\TH:i:s');
        $totals = [];
        foreach ($s['usage'] as $usage) {
            if ($usage['at'] < $start || $usage['at'] >= $endDate) {
                continue;
            }
            $trigger = match ($s['jobs'][$usage['job']]['kind'] ?? null) {
                'wake'=>'wake',
                'user'=>'user',
                'mission', 'message_agent', 'submit_result'=>'mission',
                'message_master', 'message_tutor'=>'tutor_exchange',
                default=>'unknown',
            };
            $agent = $usage['agent'];
            $key = $agent.'|'.$trigger;
            $totals[$key] ??= compact('agent','trigger') + self::EMPTY_USAGE;
            self::addUsage($totals[$key],$usage);
        }
        return array_values($totals);
    }

    public static function usageByDecision(array $s, ?\DateTimeImmutable $from, ?\DateTimeImmutable $until): array
    {
        [$start,$end] = self::periodBounds($s,$from,$until);
        $endDate = $end->format('Y-m-d\TH:i:s');
        $decisions = Decisions::byCall($s);
        $silent = [];
        foreach ($decisions as $call=>$items) {
            $jobId = $s['usage'][$call]['job'];
            $job = $s['jobs'][$jobId] ?? [];
            if (count($items) === 1 && $items[0]['type'] === 'no_action' && !isset($items[0]['call_id']) && !isset($items[0]['tool_event'])
                && ($job['kind'] ?? null) === 'wake' && $job['status'] === 'done') {
                $silent[$jobId] = true;
            }
        }

        $totals = $includedWakes = [];
        $wakeTotal = self::EMPTY_USAGE;
        foreach ($s['usage'] as $call=>$usage) {
            if ($usage['at'] < $start || $usage['at'] >= $endDate) {
                continue;
            }
            $decision = Decisions::category($decisions[$call] ?? []);
            $totals[$decision] ??= ['id'=>$decision,'label'=>Decisions::label($decision)] + self::EMPTY_USAGE;
            self::addUsage($totals[$decision],$usage);
            if (isset($silent[$usage['job']])) {
                $includedWakes[$usage['job']] = true;
                self::addUsage($wakeTotal,$usage);
            }
        }
        return ['decisions'=>array_values($totals),'silent_wakes'=>$wakeTotal+['executions'=>count($includedWakes)]];
    }

    private static function addUsage(array &$total, array $usage): void
    {
        $cost = $usage['status'] === 'recorded' ? $usage['cost'] ?? null : null;
        ++$total['calls'];
        $total['input'] += $usage['input'] ?? 0;
        $total['output'] += $usage['output'] ?? 0;
        $total['cost'] += $cost ?? 0;
        $total['unknown_tokens'] += isset($usage['input'],$usage['output']) ? 0 : 1;
        $total['unknown_cost'] += $cost === null ? 1 : 0;
    }

    private static function periodBounds(array $s, ?\DateTimeImmutable $from, ?\DateTimeImmutable $until): array
    {
        $daily = $s['settings']['period'] === 'day';
        $start = ($from?->format('Y-m-d') ?? date($daily ? 'Y-m-d' : 'Y-m-01')).'T00:00:00';
        $end = $until ?? (new \DateTimeImmutable($start))->modify($daily ? '+1 day' : '+1 month');
        return [$start,$end];
    }

    private static function charge(int $tokens, int $rate): int
    {
        return intdiv($tokens * $rate + 999999, 1000000);
    }

    public static function reserve(array &$s, string $agent, string $model, array $cfg, string $job): string
    {
        // Full model context is a conservative input bound, independent of tokenizer and prompts.
        $maximum = self::charge($cfg['context'], $cfg['input_rate']) + self::charge($cfg['output'], $cfg['output_rate']);
        if ($maximum > self::summary($s, $agent)['available']) {
            throw new DomainException('Budget insuffisant pour couvrir cet appel.');
        }
        $id = Workspace::id();
        $s['usage'][$id] = compact('agent','model','job') + ['at'=>date(DATE_ATOM),'status'=>'held','reserved'=>$maximum];
        return $id;
    }

    public static function settle(array &$s, string $id, array $cfg, ?array $counts): void
    {
        $r = &$s['usage'][$id];
        if ($r['status'] !== 'held') {
            throw new DomainException('Appel déjà rapproché.');
        }
        if ($counts === null || !is_int($counts['input'] ?? null) || !is_int($counts['output'] ?? null)
            || $counts['input'] < 0 || $counts['output'] < 0) {
            $r['uncertain'] = true;
            return;
        }
        $cost = self::charge($counts['input'],$cfg['input_rate']) + self::charge($counts['output'],$cfg['output_rate']);
        $r = array_merge($r, $counts, ['cost'=>$cost,'status'=>'recorded']);
    }

    public static function reconcile(array &$s, string $id, int $cost): void
    {
        $r = Workspace::item($s['usage'],$id);
        $interrupted = ($s['jobs'][$r['job']]['status'] ?? '') === 'interrupted';
        if ($r['status'] !== 'held' || (empty($r['uncertain']) && !$interrupted)) {
            throw new DomainException('Seuls les appels à l’issue inconnue peuvent être rapprochés.');
        }
        $s['usage'][$id] = array_merge($r,['cost'=>$cost,'status'=>'recorded','reconciled'=>true]);
        Workspace::event($s,'budget','Dépense rapprochée manuellement',$r['agent']);
    }
}
