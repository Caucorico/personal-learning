import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { action, post } from './api/client';
import { ActionDialog } from './components/forms/ActionDialog';
import { actionForm } from './components/forms/actionForm';
import { Empty, Pending } from './components/ui';
import { useResource } from './hooks/useResource';
import { Activity } from './pages/Activity';
import { Agenda } from './pages/Agenda';
import { Agents } from './pages/Agents';
import { Home } from './pages/Home';
import { Projects } from './pages/Projects';
import { Prompts } from './pages/Prompts';
import { Revision } from './pages/Revision';
import { Rooms } from './pages/Rooms';
import { Settings } from './pages/Settings';
import { Statistics } from './pages/Statistics';
import { Tasks } from './pages/Tasks';
import { Telegram } from './pages/Telegram';
import { Work } from './pages/Work';
import { date } from './utils/format';

const pages = {
    today: ['Aujourd’hui', '◐', 'project', '＋ Nouveau projet'],
    rooms: ['Salons', '◧', 'room', '＋ Nouveau salon'],
    telegram: ['Telegram', '↗'],
    projects: ['Projets', '▤', 'project', '＋ Nouveau projet'],
    tasks: ['Tâches', '✓', 'task', '＋ Nouvelle tâche'],
    revision: ['Révision', '▱'],
    agenda: ['Agenda', '▦', 'slot', '＋ Créneau'],
    agents: ['Assistants', '◎', 'agent', '＋ Assistant'],
    activity: ['Activité', '≋'],
    statistics: ['Statistiques', '▥'],
    prompts: ['Prompts', '¶'],
    settings: ['Réglages', '⚙']
};

function subscribeToHash(callback) {
    window.addEventListener('hashchange', callback);
    return () => window.removeEventListener('hashchange', callback);
}

const getHash = () => window.location.hash;
const snapshotFingerprint = state => JSON.stringify({ ...state, now: state.now.slice(0, 10) });

function Page({ page, id, lesson, search, state, openForm, composer, period, setPeriod, refresh }) {
    switch (page) {
    case 'work': return Object.hasOwn(state.documents, id) ? <Work id={id} /> : <Empty>Document indisponible.</Empty>;
    case 'projects': return <Projects key={id} state={state} id={id} lesson={lesson} openForm={openForm}
        refresh={refresh} notify={composer.notify} />;
    case 'tasks': return <Tasks state={state} openForm={openForm} refresh={refresh} notify={composer.notify} />;
    case 'revision': return <Revision key={id} state={state} initialProject={id} openForm={openForm} drafts={composer.drafts} />;
    case 'rooms': return <Rooms state={state} id={id} composer={composer} openForm={openForm} />;
    case 'telegram': return <Telegram state={state} />;
    case 'agenda': return <Agenda state={state} openForm={openForm} />;
    case 'agents': return <Agents state={state} openForm={openForm} />;
    case 'activity': return <Activity state={state} search={search} period={period} setPeriod={setPeriod} />;
    case 'statistics': return <Statistics state={state} period={period} setPeriod={setPeriod} />;
    case 'prompts': return <Prompts state={state} id={id} search={search} refresh={refresh} notify={composer.notify} />;
    case 'settings': return <Settings state={state} openForm={openForm} refresh={refresh} />;
    default: return <Home state={state} composer={composer} />;
    }
}

export function App({ username }) {
    const hash = useSyncExternalStore(subscribeToHash, getHash);
    const [path, search = ''] = hash.slice(1).split('?');
    const [requested, id, lesson] = path.split('/');
    const page = requested === 'work' || Object.hasOwn(pages, requested) ? requested : 'today';
    const [title, , formKind, formLabel] = pages[page] || ['Document de mission'];

    const [revision, setRevision] = useState(0);
    const { data: state, error } = useResource('/api/state?events=preview', {
        interval: 3000, revision, fingerprint: snapshotFingerprint
    });
    const [period, setPeriod] = useState('budget');
    const [form, setForm] = useState(null);
    const [notice, setNotice] = useState(null);
    const [signingOut, setSigningOut] = useState(false);
    const main = useRef(null);
    const drafts = useRef(new Map());
    const pendingMessages = useRef(new Map());

    useEffect(() => {
        if (!notice) return;
        const timer = setTimeout(() => setNotice(null), 5500);
        return () => clearTimeout(timer);
    }, [notice]);

    const refresh = () => setRevision(value => value + 1);
    const notify = text => setNotice({ text });
    const openForm = (kind, entity = '', defaults) => setForm(actionForm(kind, entity, state, defaults));

    async function signOut() {
        setSigningOut(true);
        try {
            await post('/auth/logout', {});
            window.location.reload();
        } catch (error) {
            notify(error.message);
            setSigningOut(false);
        }
    }

    async function sendMessage(room, text) {
        const key = room + '|' + text;
        if (!pendingMessages.current.has(key)) pendingMessages.current.set(key, crypto.randomUUID());
        await action('message', { room, text, request_id: pendingMessages.current.get(key) });
        pendingMessages.current.delete(key);
        location.hash = 'rooms/' + room;
        refresh();
    }

    return <>
        <a className="skip" href="#main" onClick={event => {
            event.preventDefault();
            main.current.focus();
        }}>Aller au contenu</a>
        <div className="shell">
            <aside className="sidebar">
                <a className="brand" href="#today"><span className="mark" aria-hidden="true">a.</span><span>Atelier<small>Personnel</small></span></a>
                <nav aria-label="Navigation principale" id="nav">
                    {Object.entries(pages).map(([key, [label, icon]]) => <a key={key} href={'#' + key}
                        aria-current={page === key ? 'page' : undefined}><i aria-hidden="true">{icon}</i>{label}</a>)}
                </nav>
                <div className="identity"><b aria-hidden="true">●</b><span>{username}</span></div>
            </aside>
            <main id="main" tabIndex={-1} ref={main}>
                <div className="topline">
                    <span>Atelier personnel <span aria-hidden="true">/</span> <b>{title}</b></span>
                    <div className="topline-actions">
                        {state && <time>{date(state, state.now, { weekday: 'long', day: 'numeric', month: 'long' })}</time>}
                        <button className="secondary" type="button" disabled={signingOut} onClick={signOut}>Se déconnecter</button>
                    </div>
                </div>
                <header className="pagehead">
                    <h1>{title}</h1>
                    <div>{state && formKind && <button type="button" onClick={() => openForm(formKind)}>{formLabel}</button>}</div>
                </header>
                <div id="content" aria-busy={!state && !error}>
                    {(error || !state) && <Pending error={error}>Ouverture de l’atelier…</Pending>}
                    {state && <Page page={page} id={id} lesson={lesson} search={search} state={state} openForm={openForm}
                        composer={{ drafts: drafts.current, sendMessage, notify }} period={period} setPeriod={setPeriod} refresh={refresh} />}
                </div>
            </main>
        </div>
        {form && <ActionDialog form={form} onClose={() => setForm(null)} onSaved={message => {
            refresh();
            notify(message || 'Enregistré.');
        }} />}
        <div id="notice" role="status" aria-live="polite">{notice?.text}</div>
    </>;
}
