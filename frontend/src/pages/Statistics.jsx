import { useState } from 'react';
import { Empty, Panel, Pending } from '../components/ui';
import { DecisionTimeline } from '../components/statistics/DecisionTimeline';
import { UsagePeriodSelect } from '../components/UsagePeriodSelect';
import { useResource } from '../hooks/useResource';
import { agentName, fmt, usd } from '../utils/format';
import '../styles/statistics.css';

const triggers = {
    wake: 'Réveils automatiques',
    user: 'Messages utilisateur',
    mission: 'Missions et échanges de mission',
    tutor_exchange: 'Échanges privés avec les tuteurs',
    unknown: 'Déclencheur inconnu'
};
const percentage = new Intl.NumberFormat('fr-FR', { style: 'percent', maximumFractionDigits: 1 });

function sumUsage(rows) {
    return rows.reduce((total, row) => ({
        value: total.value + row.value,
        calls: total.calls + row.calls,
        missing: total.missing + row.missing
    }), { value: 0, calls: 0, missing: 0 });
}

function displayedAmount(row, format) {
    return row.calls > 0 && row.missing === row.calls && row.value === 0 ? 'Inconnu' : format(row.value);
}

function usageForUnit(row, money) {
    return { ...row, value: money ? row.cost : row.input + row.output, missing: money ? row.unknown_cost : row.unknown_tokens };
}

function UsageDetail({ row, money }) {
    return <small className="muted">{fmt.format(row.calls)} appel{row.calls === 1 ? '' : 's'}
        {row.missing > 0 && <> · {fmt.format(row.missing)} sans {money ? 'coût connu' : 'compteurs complets'}</>}
    </small>;
}

function UsagePie({ rows, total }) {
    let start = 0;
    const sectors = rows.filter(row => row.value > 0).map(row => {
        const end = start + row.value;
        const color = `var(--statistics-${row.trigger})`;
        const sector = `${color} ${start / total}turn, ${color} ${end / total}turn`;
        start = end;
        return sector;
    });
    return <div className="statistics-pie" style={{ backgroundImage: `conic-gradient(${sectors.join(', ')})` }} aria-hidden="true" />;
}

function UsageBars({ rows, scale, format, money, shareTotal = 0 }) {
    return <ul className="statistics-bars">
        {rows.map(row => <li key={row.id} data-trigger={row.trigger}>
            <div className="statistics-bar-label">
                <strong>{row.label}</strong>
                <span>{displayedAmount(row, format)}
                    {shareTotal > 0 && row.value > 0 && <small className="statistics-share">{percentage.format(row.value / shareTotal)}</small>}
                </span>
            </div>
            <meter className="statistics-meter" min={0} max={scale} value={row.value} aria-hidden="true" />
            <UsageDetail row={row} money={money} />
        </li>)}
    </ul>;
}

export function Statistics({ state, period, setPeriod }) {
    const [money, setMoney] = useState(false);
    const [trigger, setTrigger] = useState('all');
    const revision = JSON.stringify([state.eventCount, state.budget, state.now.slice(0, 10)]);
    const { data, error } = useResource('/api/statistics?period=' + period, { revision });
    const { data: decisionStats, error: decisionError } = useResource('/api/statistics/decisions?period=' + period, { revision });
    const format = money ? usd : value => fmt.format(value) + (value === 1 ? ' token' : ' tokens');
    const rows = (data ?? []).map(row => usageForUnit(row, money));
    const decisions = (decisionStats?.decisions ?? []).map(row => usageForUnit(row, money))
        .sort((a, b) => b.value - a.value || b.calls - a.calls || a.label.localeCompare(b.label, 'fr'));
    const silentWakes = decisionStats && usageForUnit(decisionStats.silent_wakes, money);
    const total = sumUsage(rows);
    const byTrigger = Object.entries(triggers).map(([id, label]) => ({
        id, label, trigger: id, ...sumUsage(rows.filter(row => row.trigger === id))
    }));
    const visibleTriggers = byTrigger.filter(row => row.calls || ['wake', 'user'].includes(row.id) || row.id === trigger);
    const filtered = trigger === 'all' ? rows : rows.filter(row => row.trigger === trigger);
    const callsByAssistant = new Map();
    for (const row of filtered) {
        const calls = callsByAssistant.get(row.agent) ?? [];
        calls.push(row);
        callsByAssistant.set(row.agent, calls);
    }
    const byAssistant = Array.from(callsByAssistant, ([id, calls]) => ({
        id, label: agentName(state, id), trigger, ...sumUsage(calls)
    })).sort((a, b) => b.value - a.value || b.calls - a.calls || a.label.localeCompare(b.label, 'fr'));
    const scale = Math.max(1, total.value);
    const triggerPicker = <select aria-label="Déclencheur des appels par assistant" value={trigger} onChange={event => setTrigger(event.target.value)}>
        <option value="all">Tous les déclencheurs</option>
        {visibleTriggers.map(row => <option key={row.id} value={row.id}>{row.label}</option>)}
    </select>;

    return <div className="stack">
        <section className="panel statistics-overview" aria-labelledby="statistics-total">
            <div>
                <h2 id="statistics-total">Total de la période</h2>
                {data && <>
                    <p className="money">{displayedAmount(total, format)}</p>
                    <UsageDetail row={total} money={money} />
                </>}
            </div>
            <div className="statistics-controls">
                <UsagePeriodSelect period={period} setPeriod={setPeriod} />
                <div className="statistics-units" role="group" aria-label="Unité des statistiques">
                    <button type="button" aria-pressed={!money} onClick={() => setMoney(false)}>Tokens</button>
                    <button type="button" aria-pressed={money} onClick={() => setMoney(true)}>Dollars US</button>
                </div>
            </div>
        </section>
        {(error || !data) && <Pending error={error} />}
        {data && (rows.length ? <div className="grid statistics-grid">
            <Panel title="Par déclencheur direct">
                <div className="statistics-breakdown">
                    {total.value > 0 && <UsagePie rows={visibleTriggers} total={total.value} />}
                    <UsageBars rows={visibleTriggers} scale={scale} format={format} money={money} shareTotal={total.value} />
                </div>
            </Panel>
            <Panel title="Par assistant" side={triggerPicker}>
                {byAssistant.length ? <UsageBars rows={byAssistant} scale={scale} format={format} money={money} />
                    : <Empty>Aucun appel pour ce déclencheur sur la période.</Empty>}
            </Panel>
        </div> : <Empty>Aucun appel sur cette période.</Empty>)}
        <div className="grid statistics-grid">
            <Panel title="Par décision">
                {(decisionError || !decisionStats) && <Pending error={decisionError} />}
                {decisionStats && (decisions.length ? <>
                    <p className="muted mini statistics-decision-note">Un tour qui demande plusieurs décisions compte une seule fois.</p>
                    <UsageBars rows={decisions} scale={scale} format={format} money={money} />
                </> : <Empty>Aucune décision sur cette période.</Empty>)}
            </Panel>
            <Panel title="Réveils sans action">
                {silentWakes && <>
                    <p className="money">{displayedAmount(silentWakes, format)}</p>
                    <p>{fmt.format(silentWakes.executions)} réveil{silentWakes.executions === 1 ? '' : 's'} · <UsageDetail row={silentWakes} money={money} /></p>
                    <p className="muted mini">Tous les tours de ces réveils, consultations comprises.</p>
                </>}
            </Panel>
        </div>
        {money && rows.length > 0 && <p className="muted mini">Les montants proviennent des tarifs configurés ou d’un rapprochement manuel.</p>}
        <DecisionTimeline state={state} />
    </div>;
}
