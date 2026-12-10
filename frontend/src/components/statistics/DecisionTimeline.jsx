import { useState } from 'react';
import { useResource } from '../../hooks/useResource';
import { fmt } from '../../utils/format';
import { Empty, Panel, Pending, SelectField } from '../ui';
import { DecisionTimelineChart } from './DecisionTimelineChart';

const units = { auto: 'Automatique', minute: 'Minute', hour: 'Heure', day: 'Jour', week: 'Semaine', month: 'Mois' };
const colors = ['#20493d', '#a94424', '#425e95', '#794676', '#69834b', '#a5771c', '#217a88', '#9c475c', '#626d79', '#624c93'];

function initialRange(now) {
    const from = new Date(now.slice(0, 10) + 'T00:00:00Z');
    const until = new Date(from);
    from.setUTCDate(from.getUTCDate() - 6);
    until.setUTCDate(until.getUTCDate() + 1);
    return { from: from.toISOString().slice(0, 16), until: until.toISOString().slice(0, 16), unit: 'auto' };
}

export function DecisionTimeline({ state }) {
    const [range, setRange] = useState(() => initialRange(state.now));
    const [draft, setDraft] = useState(range);
    const [selection, setSelection] = useState(null);
    const query = new URLSearchParams(range).toString();
    const { data, error } = useResource('/api/statistics/decisions/timeline?' + query, { revision: state.eventCount });
    const series = (data?.series ?? []).map((line, index) => ({
        ...line, color: colors[index % colors.length], dashed: index >= colors.length
    }));
    const defaults = series.slice(0, 5).map(line => line.id);
    const selected = selection ?? new Set(defaults);
    const visible = series.filter(line => selected.has(line.id));
    const showingAll = visible.length === series.length;

    function selectLine(id) {
        setSelection(previous => {
            const next = new Set(previous ?? defaults);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    }

    const field = name => ({ value: draft[name], onChange: event => setDraft({ ...draft, [name]: event.target.value }) });

    return <Panel title="Décisions dans le temps" side={data && <small>Par {units[data.unit].toLowerCase()}</small>}>
        <form className="decision-timeline-filters" onSubmit={event => {
            event.preventDefault();
            setRange(draft);
        }}>
            <label>Début<input type="datetime-local" name="from" required {...field('from')} /></label>
            <label>Fin<input type="datetime-local" name="until" required {...field('until')} /></label>
            <SelectField name="unit" label="Unité de temps" options={units} {...field('unit')} />
            <button type="submit">Appliquer</button>
        </form>
        <p className="muted mini decision-timeline-timezone">Fuseau horaire · {state.timezone}</p>
        {(error || !data) && <Pending error={error} />}
        {data && (series.length ? <>
            <fieldset className="decision-timeline-series">
                <legend>Courbes</legend>
                <div className="decision-timeline-choices">
                    {series.map(line => <label key={line.id}>
                        <input type="checkbox" checked={selected.has(line.id)} onChange={() => selectLine(line.id)} />
                        <span className="decision-timeline-swatch" style={{ color: line.color }} data-dashed={line.dashed || undefined} aria-hidden="true" />
                        <span>{line.label}</span><small>{fmt.format(line.total)}</small>
                    </label>)}
                </div>
                <button className="secondary" type="button" onClick={() => setSelection(new Set(showingAll ? [] : series.map(line => line.id)))}>
                    {showingAll ? 'Tout masquer' : 'Tout afficher'}
                </button>
            </fieldset>
            {visible.length ? <DecisionTimelineChart key={query} buckets={data.buckets} unit={data.unit} series={visible} timezone={state.timezone} />
                : <Empty>Sélectionne les courbes à afficher.</Empty>}
        </> : <Empty>Aucune décision dans cette période.</Empty>)}
    </Panel>;
}
