import { Fragment, useState } from 'react';
import { useResource } from '../../hooks/useResource';
import { agentName, date, fmt, modelName, usd } from '../../utils/format';
import { Empty, Link, Panel, Pending, SelectField } from '../ui';
import { EventTrace } from './EventTrace';

const kindLabel = kind => ({ ia: 'Appel IA', mcp: 'MCP', telegram: 'Telegram' }[kind] || kind.charAt(0).toUpperCase() + kind.slice(1));
const triggerLabel = trigger => ({
    wake: 'Réveil périodique',
    user: 'Message utilisateur',
    mission: 'Mission',
    submit_result: 'Remise de bilan',
    message_agent: 'Échange de mission',
    message_master: 'Message privé au Master',
    message_tutor: 'Message privé au tuteur'
}[trigger] || trigger);

function EventRow({ event, state, onToggle }) {
    const [open, setOpen] = useState(false);
    const details = event.details || {};
    const fields = [
        ['Date', date(state, event.at, { dateStyle: 'full', timeStyle: 'long' })],
        ['Assistant', agentName(state, event.agent)], ['Mission', event.mission],
        ['Justification du choix', details.model_reason],
        ['Salon', details.room_id && (state.rooms[details.room_id]?.name || details.room_id)],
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
    if (event.kind === 'ia') {
        const cost = Number.isInteger(details.cost) ? usd(details.cost) : (details.outcome === 'En cours' ? 'En attente' : 'Inconnu');
        fields.push([details.reconciled ? 'Coût confirmé' : 'Coût estimé', cost]);
    }
    if (Number.isInteger(details.model_calls)) {
        fields.push(['Appels au modèle', fmt.format(details.model_calls)]);
        if (details.unmeasured_calls === 0 || details.unmeasured_calls < details.model_calls) {
            fields.push([details.unmeasured_calls ? 'Tokens mesurés (partiel)' : 'Tokens de l’exécution',
                `${fmt.format(details.job_input)} en entrée + ${fmt.format(details.job_output)} en sortie = ${fmt.format(details.job_input + details.job_output)} au total`]);
        }
        if (details.unmeasured_calls) fields.push(['Appels sans compteurs', fmt.format(details.unmeasured_calls)]);
        if (details.job_cost !== undefined) {
            const cost = Number.isInteger(details.job_cost)
                ? usd(details.job_cost) + (details.unpriced_calls ? ' (partiel)' : '')
                : 'Inconnu';
            fields.push(['Coût total de l’exécution', cost]);
            if (details.unpriced_calls) fields.push(['Appels sans coût connu', fmt.format(details.unpriced_calls)]);
        }
    }
    if (event.kind === 'erreur' || details.error) {
        if (details.error && details.error !== event.text) fields.push(['Événement', event.text]);
        fields.push(['Message d’erreur', details.error || event.text]);
    } else {
        fields.push(['Message', event.text]);
    }
    const stamp = date(state, event.at, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    const decisions = event.decisions?.map(decision => decision.label).join(' · ');
    const title = event.kind === 'ia'
        ? [decisions || triggerLabel(details.trigger), details.round && 'Tour ' + details.round, modelName(state, details.model)].filter(Boolean).join(' · ') || event.text
        : event.text;
    const promptUrl = details.prompt_version && details.prompt_situation && (state.agents[event.agent] || state.mission_agents[event.agent])
        ? 'prompts/' + encodeURIComponent(event.agent) + '?' + new URLSearchParams({
            situation: details.prompt_situation, version: details.prompt_version
        })
        : null;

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
        {event.has_trace ? <EventTrace id={event.id} open={open} collapsible={event.kind === 'ia'} /> : event.has_trace === false && <p className="muted mini">
            {event.kind === 'ia' ? 'Le prompt et la réponse de cet ancien appel n’ont pas été enregistrés.'
                : 'Arguments et réponse non enregistrés pour cet appel.'}
        </p>}
        {(details.job || promptUrl) && <div className="toolbar">
            {details.job && <Link to={'activity?job=' + encodeURIComponent(details.job)}>Voir toute l’exécution</Link>}
            {promptUrl && <Link to={promptUrl}>Voir la version du prompt</Link>}
        </div>}
    </details>;
}

function JournalFilters({ log, query, state }) {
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
        {job && <p>Exécution <code>{job}</code> · Tous les tours et outils associés au même déclenchement.</p>}
        <form id="event-filters" onSubmit={filter}>
            {job && <input type="hidden" name="job" value={job} />}
            <SelectField name="kind" label="Type" options={{ '': 'Tous les types', ...types }} defaultValue={query.get('kind') || ''} />
            <SelectField name="agent" label="Assistant" options={{ '': 'Tous les assistants', ...agents }} defaultValue={query.get('agent') || ''} />
            <label>Rechercher<input type="search" name="q" maxLength={250} placeholder="Message, erreur, outil…" defaultValue={query.get('q') || ''} /></label>
            <button type="submit">Filtrer</button>
            {['kind', 'agent', 'q', 'job'].some(key => query.get(key)) && <Link to="activity">Effacer les filtres</Link>}
        </form>
    </>;
}

export function EventJournal({ state, search, revision }) {
    const query = new URLSearchParams(search);
    query.delete('model_call');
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
