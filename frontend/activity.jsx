import { Fragment, useEffect, useState } from 'react';
import { request, useResource } from './api';
import { Budget, Chip, Empty, Link, Panel, Pending, Row, SelectField, agentName, date, fmt, modelName, usd } from './ui';

const kindLabel = kind => ({ ia: 'Appel IA', mcp: 'MCP', telegram: 'Telegram' }[kind] || kind.charAt(0).toUpperCase() + kind.slice(1));
const triggerLabel = trigger => ({
    wake: 'Réveil périodique',
    user: 'Message utilisateur',
    mission: 'Mission',
    submit_result: 'Remise de bilan',
    message_agent: 'Échange interne'
}[trigger] || trigger);

function readableJson(value) {
    if (typeof value === 'string') {
        try { value = JSON.parse(value); } catch { return value; }
    }
    return JSON.stringify(value, null, 2);
}

function ModelTrace({ trace }) {
    let prompt = trace.pending ? 'Préparation de la requête…' : 'Requête indisponible.';
    if (trace.request !== null) {
        try {
            const payload = JSON.parse(trace.request);
            const messages = (payload.input ?? payload.messages ?? []).map(item =>
                typeof item.content === 'string' ? item.role + '\n' + readableJson(item.content) : readableJson(item));
            prompt = [payload.instructions ?? payload.system, ...messages].join('\n\n');
        } catch {
            prompt = trace.request;
        }
    }

    let response = readableJson(trace.response);
    if (trace.response === null) {
        response = trace.pending ? 'En attente de la réponse…' : 'Aucune réponse enregistrée.';
    } else if (trace.response === '') {
        response = 'Le fournisseur a renvoyé un corps vide.';
    }
    return <>
        <h3>Prompt</h3><pre>{prompt}</pre>
        {trace.request !== null && <details><summary>Requête complète (JSON)</summary><pre>{trace.request}</pre></details>}
        <h3>Réponse complète</h3>
        {trace.error && <p>{trace.error}</p>}
        <pre>{response}</pre>
        {trace.response && <details><summary>Corps brut reçu</summary><pre>{trace.response}</pre></details>}
    </>;
}

function EventTrace({ id, open }) {
    const [trace, setTrace] = useState(null);
    const [error, setError] = useState('');
    const pending = trace === null || trace.pending === true;

    useEffect(() => {
        if (!open || !pending) return;
        const controller = new AbortController();
        const { signal } = controller;
        let timer;

        async function load() {
            try {
                const data = await request('/api/events/' + id + '/trace', { signal });
                if (signal.aborted) return;
                setTrace(data);
                if (data.pending) timer = setTimeout(load, 2500);
            } catch (failure) {
                if (!signal.aborted) setError(failure.message);
            }
        }

        setError('');
        load();
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [id, open, pending]);

    return <div className="journal-trace" aria-live="polite">
        {error && <p className="warn">{error} Referme puis rouvre cet événement pour réessayer.</p>}
        {trace ? (trace.kind === 'ia' ? <ModelTrace trace={trace} /> : <>
            <h3>Arguments</h3><pre>{JSON.stringify(trace.arguments, null, 2)}</pre>
            <h3>Réponse de l’outil</h3><pre>{JSON.stringify(trace.response, null, 2)}</pre>
        </>) : !error && 'Chargement de l’appel…'}
    </div>;
}

function EventRow({ event, state, onToggle }) {
    const [open, setOpen] = useState(false);
    const details = event.details || {};
    const fields = [
        ['Date', date(state, event.at, { dateStyle: 'full', timeStyle: 'long' })],
        ['Assistant', agentName(state, event.agent)], ['Mission', event.mission],
        ['Exécution', details.job], ['Déclencheur', triggerLabel(details.trigger)],
        ['Canal', details.channel], ['Source', details.source], ['Modèle', details.model], ['Outil', details.tool],
        ['Rôle de l’outil', details.description], ['Appel IA', details.model_call], ['Tour', details.round],
        ['Identifiant de l’appel d’outil', details.call_id], ['État', details.outcome], ['Code', details.code]
    ];
    if (details.model_call) {
        const measured = Number.isInteger(details.input_tokens) && Number.isInteger(details.output_tokens);
        fields.push(['Tokens de l’appel IA', measured
            ? `${fmt.format(details.input_tokens)} en entrée + ${fmt.format(details.output_tokens)} en sortie = ${fmt.format(details.input_tokens + details.output_tokens)} au total`
            : (details.outcome === 'En cours' ? 'En attente' : 'Consommation inconnue')]);
    }
    if (Number.isInteger(details.model_calls)) {
        fields.push(['Appels au modèle', fmt.format(details.model_calls)]);
        if (details.unmeasured_calls === 0 || details.unmeasured_calls < details.model_calls) {
            fields.push([details.unmeasured_calls ? 'Tokens mesurés (partiel)' : 'Tokens de l’exécution',
                `${fmt.format(details.job_input)} en entrée + ${fmt.format(details.job_output)} en sortie = ${fmt.format(details.job_input + details.job_output)} au total`]);
        }
        if (details.unmeasured_calls) fields.push(['Appels sans compteurs', fmt.format(details.unmeasured_calls)]);
    }
    if (event.kind === 'erreur' || details.error) {
        if (details.error && details.error !== event.text) fields.push(['Événement', event.text]);
        fields.push(['Message d’erreur', details.error || event.text]);
    } else {
        fields.push(['Message', event.text]);
    }
    const stamp = date(state, event.at, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    const title = event.kind === 'ia'
        ? [triggerLabel(details.trigger), details.round && 'Tour ' + details.round, modelName(state, details.model)].filter(Boolean).join(' · ') || event.text
        : event.text;

    return <details className="journal-entry" onToggle={change => {
        if (change.target !== change.currentTarget) return;
        const expanded = change.currentTarget.open;
        setOpen(expanded);
        onToggle(event.id, expanded);
    }}>
        <summary>
            <time dateTime={event.at}>{stamp}</time>
            <span className={event.kind === 'erreur' ? 'journal-kind journal-error' : 'journal-kind'}>{kindLabel(event.kind)}</span>
            <span className="journal-title">{title}</span>
            <span className="journal-agent">{agentName(state, event.agent)}</span>
        </summary>
        <dl>{fields.filter(([, value]) => value != null && value !== '').map(([key, value]) =>
            <Fragment key={key}><dt>{key}</dt><dd>{String(value)}</dd></Fragment>)}</dl>
        {event.has_trace ? <EventTrace id={event.id} open={open} /> : event.has_trace === false && <p className="muted mini">
            {event.kind === 'ia' ? 'Le prompt et la réponse de cet ancien appel n’ont pas été enregistrés.'
                : 'Arguments et réponse non enregistrés pour cet appel.'}
        </p>}
        {details.model_call && <Link to={'activity?model_call=' + encodeURIComponent(details.model_call)}>Voir cet appel et ses outils</Link>}
        {details.job && <Link to={'activity?job=' + encodeURIComponent(details.job)}>Voir toute l’exécution</Link>}
    </details>;
}

function JournalFilters({ log, query, state }) {
    const call = query.get('model_call');
    const job = query.get('job');
    const types = Object.fromEntries(log.kinds.map(kind => [kind, kindLabel(kind)]));
    const agents = Object.fromEntries(Object.entries(state.agents).map(([id, agent]) => [id, agent.name]));

    function filter(event) {
        event.preventDefault();
        const params = new URLSearchParams();
        for (const [key, value] of new FormData(event.currentTarget)) {
            if (value.trim()) params.set(key, value.trim());
        }
        location.hash = params.size ? 'activity?' + params : 'activity';
    }

    return <>
        {call ? <p>Appel IA <code>{call}</code> · Un tour du modèle et les outils demandés pendant ce tour.</p>
            : job && <p>Exécution <code>{job}</code> · Tous les tours et outils associés au même déclenchement.</p>}
        <form id="event-filters" onSubmit={filter}>
            {call && <input type="hidden" name="model_call" value={call} />}
            {job && <input type="hidden" name="job" value={job} />}
            <SelectField name="kind" label="Type" options={{ '': 'Tous les types', ...types }} defaultValue={query.get('kind') || ''} />
            <SelectField name="agent" label="Assistant" options={{ '': 'Tous les assistants', ...agents }} defaultValue={query.get('agent') || ''} />
            <label>Rechercher<input type="search" name="q" maxLength={250} placeholder="Message, erreur, outil…" defaultValue={query.get('q') || ''} /></label>
            <button type="submit">Filtrer</button>
            {['kind', 'agent', 'q', 'model_call', 'job'].some(key => query.get(key)) && <Link to="activity">Effacer les filtres</Link>}
        </form>
    </>;
}

function EventJournal({ state, search, revision }) {
    const query = new URLSearchParams(search);
    const [reading, setReading] = useState(null);
    const { data: log, error } = useResource('/api/events?' + query, { revision: reading?.revision ?? revision });

    function toggleEntry(id, open) {
        setReading(previous => {
            const entries = new Set(previous?.entries);
            if (open) entries.add(id);
            else entries.delete(id);
            return entries.size ? { entries, revision: previous?.revision ?? revision } : null;
        });
    }

    function pageLink(page, title) {
        if (page < 1 || page > log.pages) return <span aria-disabled="true">{title}</span>;
        const params = new URLSearchParams(query);
        params.set('page', page);
        params.set('until', log.until);
        return <Link to={'activity?' + params}>{title}</Link>;
    }

    const latest = new URLSearchParams(query);
    latest.delete('until');
    latest.delete('page');
    return <Panel title="Journal des événements" side={log && <small>{fmt.format(log.total)} événement{log.total > 1 ? 's' : ''}</small>}>
        {(error || !log) && <Pending error={error} />}
        {log && <>
            <JournalFilters log={log} query={query} state={state} />
            {log.latest > log.until && <Link to={'activity?' + latest}>Actualiser le journal</Link>}
            {log.items.length ? log.items.map(event => <EventRow key={event.id} event={event} state={state} onToggle={toggleEntry} />)
                : <Empty>Aucun événement pour cette sélection.</Empty>}
            {log.pages > 1 && <nav className="journal-pager" aria-label="Pagination du journal">
                {pageLink(log.page - 1, 'Précédente')}<span>Page {log.page} sur {log.pages}</span>{pageLink(log.page + 1, 'Suivante')}
            </nav>}
        </>}
    </Panel>;
}

function Context({ state }) {
    const context = state.context;
    if (!context) return <Empty>La première requête du Master alimentera cette estimation.</Empty>;
    const input = context.input_reported ?? context.input_estimate;
    return <>
        <div className="money">≈ {fmt.format(context.remaining_estimate)}</div>
        <p className="muted mini">tokens disponibles sur {fmt.format(context.window)}</p>
        <progress className="progress" max={context.window} value={Math.min(context.window, context.output_reserved + input)} />
        <small>{context.input_reported === undefined && '≈ '}{fmt.format(input)} en entrée · {fmt.format(context.output_reserved)} réservés en sortie<br />
            {modelName(state, context.model)} · {date(state, context.at, { hour: '2-digit', minute: '2-digit' })}</small>
    </>;
}

const periods = { budget: 'Période du budget', today: 'Aujourd’hui', month: 'Ce mois', previous: 'Mois précédent', all: 'Depuis le début' };
const usageHeaders = ['Agent', 'Modèle', 'Appels', 'Entrée', 'Sortie', 'Coût estimé'];

function Usage({ state, period, setPeriod, revision }) {
    const { data, error } = useResource(period === 'budget' ? null : '/api/usage?period=' + period, { revision });
    const totals = period === 'budget' ? state.budget.by_agent_model : data;
    const picker = <select id="usage-period" aria-label="Période de consommation" value={period} onChange={event => setPeriod(event.target.value)}>
        {Object.entries(periods).map(([id, title]) => <option key={id} value={id}>{title}</option>)}
    </select>;
    return <Panel title="Consommation par agent" side={picker}>
        {(error || !totals) && <Pending error={error} />}
        {totals && (totals.length ? <div className="tablewrap"><table>
            <thead><tr>{usageHeaders.map(label => <th key={label} scope="col">{label}</th>)}</tr></thead>
            <tbody>{totals.map(row => {
                const suffix = row.unknown_tokens ? ' + inconnu' : '';
                return <tr key={row.agent + '|' + row.model}>
                    <td>{agentName(state, row.agent)}</td><td>{row.model}</td><td>{fmt.format(row.calls)}</td>
                    <td>{fmt.format(row.input) + suffix}</td><td>{fmt.format(row.output) + suffix}</td><td>{usd(row.cost)}</td>
                </tr>;
            })}</tbody>
        </table></div> : <Empty>Aucun appel comptabilisé.</Empty>)}
    </Panel>;
}

export function Activity({ state, search, openForm, period, setPeriod }) {
    const revision = JSON.stringify([state.eventCount, state.budget, state.context, state.holds, state.now.slice(0, 10)]);
    return <div className="stack">
        <div className="grid">
            <Panel title="Budget de la période"><Budget state={state} /></Panel>
            <Panel title="Contexte du Master"><Context state={state} /></Panel>
        </div>
        <EventJournal key={search} state={state} search={search} revision={revision} />
        <Usage state={state} period={period} setPeriod={setPeriod} revision={revision} />
        {state.holds.length > 0 && <Panel title="Réservations en attente">
            {state.holds.map(hold => <Row key={hold.id} title={agentName(state, hold.agent) + ' · ' + usd(hold.reserved)}
                description={modelName(state, hold.model) + ' · ' + date(state, hold.at)}
                side={hold.can_reconcile
                    ? <button type="button" className="secondary" onClick={() => openForm('reconcile', hold.id)}>Rapprocher</button>
                    : <Chip>En cours</Chip>} />)}
        </Panel>}
    </div>;
}
