import { useState } from 'react';
import { action } from '../api/client';
import { Chip, Link, Panel, Pending, SelectField } from '../components/ui';
import { useResource } from '../hooks/useResource';
import { date, fmt, modelName } from '../utils/format';

const versionName = id => id === 1 ? 'Version d’origine' : 'Version ' + id;
const agentsUrl = page => page > 1 ? 'prompts?page=' + page : 'prompts';

function assistantUrl(agent, { situation, version, page, from } = {}) {
    const query = new URLSearchParams();
    if (situation) query.set('situation', situation);
    if (version) query.set('version', version);
    if (page > 1) query.set('page', page);
    if (from > 1) query.set('from', from);
    return 'prompts/' + encodeURIComponent(agent) + (query.size ? '?' + query : '');
}

function Pagination({ index, url, label }) {
    if (index.pages < 2) return null;
    return <nav className="journal-pager prompt-pager" aria-label={label}>
        {index.page > 1 ? <Link to={url(index.page - 1)}>Précédente</Link> : <span aria-disabled="true">Précédente</span>}
        <span>Page {index.page} sur {index.pages}</span>
        {index.page < index.pages ? <Link to={url(index.page + 1)}>Suivante</Link> : <span aria-disabled="true">Suivante</span>}
    </nav>;
}

function PromptAgents({ state, page }) {
    const { data: index, error } = useResource('/api/prompts?page=' + encodeURIComponent(page), { interval: 3000 });
    return <Panel title="Assistants" side={index && <small>{fmt.format(index.total)} assistant{index.total === 1 ? '' : 's'}</small>}>
        {(!index || error) && <Pending error={error}>Chargement des assistants…</Pending>}
        {index && <>
            <ul className="prompt-versions">
                {index.items.map(agent => <li key={agent.id}>
                    <a href={'#' + assistantUrl(agent.id, { from: index.page })}>
                        <span><strong>{agent.name}</strong><small>{modelName(state, agent.model)}</small></span>
                        {agent.mission_agent && <Chip>Mission ponctuelle</Chip>}
                        <span aria-hidden="true">↗</span>
                    </a>
                </li>)}
            </ul>
            <Pagination index={index} url={agentsUrl} label="Pagination des assistants" />
        </>}
    </Panel>;
}

function VersionHistory({ index, selectedId, state, url }) {
    return <>
        <ul className="prompt-versions">
            {index.items.map(version => <li key={version.id}>
                <a href={'#' + url({ version: version.id })} aria-current={version.id === selectedId ? 'true' : undefined}>
                    <span>
                        <strong>{versionName(version.id)}</strong>
                        {version.at && <time dateTime={version.at}>
                            {date(state, version.at, { dateStyle: 'short', timeStyle: 'short' })}
                        </time>}
                    </span>
                    {version.id === index.active_id && <Chip>Active</Chip>}
                </a>
            </li>)}
        </ul>
        <Pagination index={index} url={page => url({ page })} label="Pagination des versions" />
    </>;
}

function AssistantPrompts({ state, agent, query, refresh, notify }) {
    const [revision, setRevision] = useState(0);
    const [drafts, setDrafts] = useState({});
    const [editing, setEditing] = useState(null);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState(null);
    const page = query.get('page') || '1';
    const from = query.get('from');
    const chosenSituation = query.get('situation');
    const chosenVersion = query.get('version');
    const endpoint = '/api/prompts/' + encodeURIComponent(agent);
    const params = new URLSearchParams({ page });
    if (chosenSituation) params.set('situation', chosenSituation);
    const { data: index, error: indexError } = useResource(endpoint + '?' + params, { interval: 3000, revision });
    const situation = index?.situation;
    const pinnedId = editing && editing.situation === situation ? editing.id : null;
    const selectedId = chosenVersion === null ? pinnedId ?? index?.active_id : Number(chosenVersion);
    const versionUrl = situation && (chosenVersion || selectedId)
        ? endpoint + '/' + encodeURIComponent(situation) + '/' + encodeURIComponent(chosenVersion || selectedId)
        : null;
    const { data: version, error: versionError } = useResource(versionUrl);
    const active = selectedId === index?.active_id;
    const draftKey = situation + '/' + selectedId;
    const value = drafts[draftKey] ?? version?.text;
    const modified = version && value !== version.text;

    function url(overrides = {}) {
        return assistantUrl(agent, { situation, version: selectedId, page: index?.page, from, ...overrides });
    }

    function updateDraft(text) {
        setFeedback(null);
        setDrafts(current => ({ ...current, [draftKey]: text }));
        if (chosenVersion === null) setEditing(text === null ? null : { situation, id: selectedId });
    }

    async function apply(name, args, success) {
        const opened = window.location.hash;
        setBusy(true);
        setFeedback(null);
        try {
            const updated = await action(name, { agent, situation, ...args });
            if (name === 'save_prompt') {
                setDrafts(current => ({ ...current, [draftKey]: null }));
                setEditing(current => current?.situation === situation && current.id === selectedId ? null : current);
                if (window.location.hash === opened) {
                    location.hash = url({ version: updated, page: 1 });
                }
            }
            setRevision(value => value + 1);
            refresh();
            notify(success);
        } catch (error) {
            setFeedback({ key: draftKey, message: error.message });
        } finally {
            setBusy(false);
        }
    }

    return <div className="stack">
        <div><Link to={agentsUrl(from)}>← Tous les assistants</Link></div>
        <div className="prompt-layout">
            <Panel title={index?.assistant.name || 'Prompt de l’assistant'}
                side={index && <Chip>{modelName(state, index.assistant.model)}</Chip>}>
                {(!index || indexError) && <Pending error={indexError}>Chargement du prompt…</Pending>}
                {index && <>
                    <SelectField name="prompt_situation" label="Situation" options={index.situations}
                        value={situation} disabled={busy} onChange={event => {
                            location.hash = url({ situation: event.target.value, version: null, page: 1 });
                        }} />
                    {(!version || versionError) && <Pending error={versionError}>Chargement de la version…</Pending>}
                    {version && <>
                        <div className="prompt-version-status">
                            <Chip>{versionName(version.id)}{active ? ' · active' : ''}</Chip>
                            {!active && <Link to={url({ version: index.active_id, page: 1 })}>Voir la version active</Link>}
                        </div>
                        <form onSubmit={event => {
                            event.preventDefault();
                            if (modified) apply('save_prompt', { text: value }, 'Nouvelle version enregistrée et activée.');
                        }}>
                            <label htmlFor="prompt-text">Texte intégral du prompt</label>
                            <textarea id="prompt-text" className="prompt-text" rows={17} maxLength={100000}
                                value={value} spellCheck={false} disabled={busy} onChange={event => updateDraft(event.target.value)} />
                            <div className="toolbar">
                                <button type="submit" disabled={!modified || busy}>Enregistrer et activer</button>
                                {modified && <button type="button" className="secondary" disabled={busy}
                                    onClick={() => updateDraft(null)}>Annuler les modifications</button>}
                                {!active && <button type="button" className="secondary" disabled={busy || modified}
                                    onClick={() => apply('activate_prompt', { id: version.id }, 'Version activée.')}>Activer cette version</button>}
                            </div>
                        </form>
                    </>}
                    {feedback?.key === draftKey && <Pending error={feedback.message} />}
                </>}
            </Panel>
            <Panel title="Historique des versions" side={index && <small>{fmt.format(index.total)}</small>}>
                {(!index || indexError) && <Pending error={indexError}>Chargement de l’historique…</Pending>}
                {index && <VersionHistory index={index} selectedId={selectedId} state={state} url={url} />}
            </Panel>
        </div>
    </div>;
}

export function Prompts({ state, id, search, refresh, notify }) {
    const query = new URLSearchParams(search);
    return id
        ? <AssistantPrompts key={id} state={state} agent={id} query={query} refresh={refresh} notify={notify} />
        : <PromptAgents state={state} page={query.get('page') || '1'} />;
}
