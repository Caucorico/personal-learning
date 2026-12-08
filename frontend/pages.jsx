import { useLayoutEffect, useRef, useState } from 'react';
import { useResource } from './api';
import { Budget, CardLink, Chip, Empty, Link, Panel, Pending, Row, agentName, date, modelName, statuses, usd } from './ui';

const repeats = { once: 'Ponctuel', daily: 'Chaque jour', weekly: 'Chaque semaine' };
const deliveries = {
    queued: 'En attente',
    sending: 'En cours d’envoi',
    sent: 'Accepté par Telegram',
    failed: 'Refusé',
    unknown: 'Envoi non confirmé'
};

function Slots({ slots, openForm }) {
    if (!slots.length) return <Empty>Aucun créneau prévu sur les quatorze prochains jours.</Empty>;
    return slots.map(slot => {
        const key = slot.id + '|' + slot.original;
        const start = slot.start.replace('T', ' · ').replace(/^(\d{4})-(\d{2})-(\d{2})/, '$3/$2/$1');
        return <Row key={key} title={slot.title} description={start + ' · ' + repeats[slot.repeat]}
            side={openForm && <button type="button" className="secondary" onClick={() => openForm('postpone', key)}>Reporter</button>} />;
    });
}

function Composer({ room, draftKey, drafts, sendMessage, notify }) {
    const [text, setText] = useState(() => drafts.get(draftKey) || '');
    const [sending, setSending] = useState(false);

    async function submit(event) {
        event.preventDefault();
        if (sending) return;
        setSending(true);
        try {
            await sendMessage(room, text);
            drafts.delete(draftKey);
            setText('');
        } catch (error) {
            notify(error.message);
        } finally {
            setSending(false);
        }
    }

    return <form className="composer" onSubmit={submit}>
        <textarea aria-label="Message" name="text" placeholder="Écris ton message…" maxLength={16000}
            required readOnly={sending} value={text} onChange={event => {
                drafts.set(draftKey, event.target.value);
                setText(event.target.value);
            }} />
        <button type="submit" disabled={sending}>Envoyer <span aria-hidden="true">↗</span></button>
    </form>;
}

export function Home({ state, composer }) {
    return <div className="grid">
        <div className="stack">
            <section className="panel compose">
                <div className="meta">
                    <span className="avatar">M</span><strong>{agentName(state, 'master')}</strong>
                    <Chip>{modelName(state, state.agents.master.model)}</Chip>
                </div>
                <h2>Parler au Master</h2>
                <Composer room="general" draftKey="home" {...composer} />
            </section>
            <Panel title="Projets en cours" side={<Link to="projects">Voir tout</Link>}>
                {Object.entries(state.projects).slice(0, 4).map(([id, project]) =>
                    <CardLink key={id} to={'projects/' + id} title={project.title} summary={project.goal} />)}
            </Panel>
            <Panel title="Derniers événements" side={<Link to="activity">Journal</Link>}>
                {state.events.length ? state.events.map((event, index) =>
                    <Row key={state.eventCount - index} title={event.text} description={agentName(state, event.agent) + ' · ' + event.kind}
                        side={<small className={event.kind === 'erreur' ? 'warn' : 'time'}>
                            {date(state, event.at, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}
                        </small>} />) : <Empty>Les réveils et les actions des assistants apparaîtront ici.</Empty>}
            </Panel>
        </div>
        <div className="stack">
            <Panel title="Agenda" side={<Link to="agenda">Ouvrir</Link>}><Slots slots={state.agenda.slice(0, 3)} /></Panel>
            <Panel title="Budget IA" side={<Link to="settings">Régler</Link>}><Budget state={state} /></Panel>
        </div>
    </div>;
}

function MessageFlow({ state, messages, empty }) {
    const flow = useRef(null);
    const following = useRef(true);

    useLayoutEffect(() => {
        if (following.current) flow.current.scrollTop = flow.current.scrollHeight;
    }, [messages]);

    return <div className="flow" ref={flow} onScroll={event => {
        const { scrollHeight, scrollTop, clientHeight } = event.currentTarget;
        following.current = scrollHeight - scrollTop - clientHeight < 24;
    }}>
        {messages.length ? messages.map((message, index) => {
            const mine = message.author === 'user';
            const author = mine ? 'Moi' : agentName(state, message.author);
            const time = date(state, message.at, { dateStyle: 'short', timeStyle: 'short' });
            const delivery = message.delivery?.map(status => deliveries[status] || status).join(' / ');
            return <article className={mine ? 'bubble mine' : 'bubble'} key={index}>
                <small>{[author, time, delivery].filter(Boolean).join(' · ')}</small>
                <p>{message.text}</p>
            </article>;
        }) : <Empty>{empty}</Empty>}
    </div>;
}

export function Rooms({ state, id, composer }) {
    const roomId = Object.hasOwn(state.rooms, id) ? id : 'general';
    const room = state.rooms[roomId];
    return <div className="grid rooms">
        <Panel title="Salons">
            <div className="roomlist">
                {Object.entries(state.rooms).map(([key, item]) =>
                    <a key={key} className={key === roomId ? 'active' : undefined} href={'#rooms/' + key}>{item.name}</a>)}
            </div>
        </Panel>
        <Panel title={room.name} side={<Chip>{agentName(state, room.agent)}</Chip>}>
            <MessageFlow key={roomId} state={state} messages={state.messages.filter(message => message.room === roomId)}
                empty="Commence la conversation dans ce salon." />
            <Composer key={roomId} room={roomId} draftKey={roomId} {...composer} />
        </Panel>
    </div>;
}

export function Telegram({ state }) {
    const { data, error } = useResource('/api/telegram', { interval: 3000, fingerprint: JSON.stringify });
    return <Panel title="Conversation privée" side={<Chip>Lecture seule</Chip>}>
        {(error || !data) && <Pending error={error} />}
        {data && <MessageFlow state={state} messages={data} empty="Aucun échange avec le Master sur Telegram." />}
    </Panel>;
}

export function Projects({ state, id, lesson, openForm }) {
    if (!Object.hasOwn(state.projects, id)) {
        return <div className="cards">
            {Object.entries(state.projects).map(([key, project]) => <section key={key} className="panel">
                <div><h2>{project.title}</h2><p className="muted spaced">{project.goal}</p></div>
                <Link to={'projects/' + key}>Ouvrir le projet →</Link>
            </section>)}
        </div>;
    }
    if (lesson) return <Lesson state={state} id={id} lesson={lesson} openForm={openForm} />;
    return <Project state={state} id={id} openForm={openForm} />;
}

function lessonLabel(progress, id) {
    const status = progress?.lessons[id];
    return [id, statuses[status] || status].filter(Boolean).join(' · ');
}

function Lesson({ state, id, lesson, openForm }) {
    const project = state.projects[id];
    const local = Object.hasOwn(project.lessons || {}, lesson) ? project.lessons[lesson] : null;
    const url = !local && project.curriculum ? '/api/program?lesson=' + encodeURIComponent(lesson) : null;
    const { data, error } = useResource(url);
    const detail = local || data;
    const source = detail?.source;

    return <div className="stack">
        <Link to={'projects/' + id}>← {project.title}</Link>
        {detail ? <>
            <Panel title={source?.titre || detail.title} side={<Chip>{lessonLabel(state.progress[id], lesson)}</Chip>}>
                {source ? <>
                    <p>{source.activite}</p>
                    <Row title="Prérequis" description={source.prerequis.join(' · ')} />
                    <Row title="Critères de réussite" description={source.criteres_reussite.join(' · ')} />
                    <details><summary>Consignes du tuteur</summary><p className="prose">{source.prompt_agent}</p></details>
                </> : <p className="prose">{detail.content}</p>}
            </Panel>
            <button type="button" onClick={() => openForm('session', id + '|' + lesson)}>Consigner une séance</button>
        </> : url ? <Pending error={error} /> : <Empty>Leçon inconnue.</Empty>}
    </div>;
}

function Project({ state, id, openForm }) {
    const project = state.projects[id];
    const { data: modules, error } = useResource(project.curriculum ? '/api/program' : null);
    const progress = state.progress[id];
    const acquired = Object.values(progress?.lessons || {}).filter(status => status === 'acquis').length;
    const sessions = state.sessions.filter(session => session.project === id).reverse();
    const documents = Object.entries(state.documents).filter(([, work]) => work.project === id);
    const custom = Object.entries(project.lessons || {});

    function renderLesson(key, title) {
        return <CardLink key={key} to={'projects/' + id + '/' + key} title={title} summary={lessonLabel(progress, key)} />;
    }

    return <div className="stack">
        <Link to="projects">← Tous les projets</Link>
        <Panel title={project.title}>
            <p className="prose">{project.goal}</p>
            <p className="prose">{project.notes}</p>
            <p className="muted">{progress?.sessions || 0} séance(s) enregistrée(s) · {acquired} leçon(s) acquise(s)</p>
            <div className="toolbar spaced">
                <button type="button" className="secondary" onClick={() => openForm('project', id)}>Modifier</button>
                <button type="button" onClick={() => openForm('session', id)}>Consigner une séance</button>
            </div>
        </Panel>
        <Panel title="Séances">
            {sessions.length ? sessions.map((session, index) =>
                <Row key={sessions.length - index} title={session.summary}
                    description={[session.lesson, session.status, date(state, session.at)].filter(Boolean).join(' · ')} />)
                : <Empty>Aucune séance consignée.</Empty>}
        </Panel>
        {documents.length > 0 && <Panel title="Documents de mission">
            {documents.map(([key, work]) =>
                <CardLink key={key} to={'work/' + key} title={work.title} summary={agentName(state, work.agent)} />)}
        </Panel>}
        {(project.curriculum || custom.length > 0) && <Panel title="Parcours">
            {custom.map(([key, item]) => renderLesson(key, item.title))}
            {project.curriculum && (modules ? modules.map(module =>
                <details key={module.lessons[0]?.id || module.title}>
                    <summary>{module.title} <small> · {module.lessons.length} leçon(s)</small></summary>
                    {module.lessons.map(item => renderLesson(item.id, item.title))}
                </details>) : <Pending error={error} />)}
        </Panel>}
    </div>;
}

export function Work({ id }) {
    const { data: work, error } = useResource('/api/work?id=' + encodeURIComponent(id || ''));
    if (!work) return <Pending error={error} />;
    return <Panel title={work.title} side={work.project && <Link to={'projects/' + work.project}>Projet</Link>}>
        <p className="prose">{work.content}</p>
        {work.sources && <Row title="Sources" description={work.sources} />}
    </Panel>;
}

export function Agenda({ state, openForm }) {
    return <Panel title="Les deux prochaines semaines"><Slots slots={state.agenda} openForm={openForm} /></Panel>;
}

export function Agents({ state, openForm }) {
    return <div className="cards">
        {Object.entries(state.agents).map(([id, agent]) => <section className="panel" key={id}>
            <div className="meta"><span className="avatar">{agent.name.slice(0, 1)}</span><h2>{agent.name}</h2></div>
            <p>{agent.role}</p>
            <div><Chip>{modelName(state, agent.model)}</Chip></div>
            <div className="toolbar">
                <button type="button" className="secondary" onClick={() => openForm('agent', id)}>Configurer</button>
                <button type="button" className="secondary" onClick={() => openForm('token', id)}>Clé MCP</button>
            </div>
        </section>)}
    </div>;
}

export function Settings({ state, openForm }) {
    const { settings } = state;
    const preferences = Object.entries(state.profile);
    return <div className="grid">
        <div className="stack">
            <Panel title="Budget et nouveaux assistants">
                <Row title="Plafond commun" description={usd(settings.cap) + ' / ' + (settings.period === 'day' ? 'jour' : 'mois')} />
                <Row title="Modèle par défaut" description={modelName(state, settings.default)} />
                <button type="button" onClick={() => openForm('settings')}>Modifier les réglages</button>
            </Panel>
            <Panel title="Mes préférences" side={<button type="button" className="secondary" onClick={() => openForm('preference')}>Ajouter</button>}>
                {preferences.length ? preferences.map(([key, value]) => <Row key={key} title={key} description={value} />)
                    : <Empty>Aucune préférence enregistrée.</Empty>}
            </Panel>
        </div>
        <Panel title="Budget disponible"><Budget state={state} /></Panel>
    </div>;
}
