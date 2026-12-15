import { CardLink, Chip, Empty, Link, Panel, Pending, Row } from '../components/ui';
import { useResource } from '../hooks/useResource';
import { agentName, date, statuses } from '../utils/format';
import { ProjectTasks } from './Tasks';

export function Projects({ state, id, lesson, openForm, refresh, notify }) {
    if (!Object.hasOwn(state.projects, id)) {
        if (Object.keys(state.projects).length === 0) return <Empty>Aucun projet actif.</Empty>;
        return <div className="cards">
            {Object.entries(state.projects).map(([key, project]) => <section key={key} className="panel">
                <div><h2>{project.title}</h2><p className="muted spaced">{project.goal}</p></div>
                <Link to={'projects/' + key}>Ouvrir le projet →</Link>
            </section>)}
        </div>;
    }
    if (lesson) return <Lesson state={state} id={id} lesson={lesson} openForm={openForm} />;
    return <Project state={state} id={id} openForm={openForm} refresh={refresh} notify={notify} />;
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

function Project({ state, id, openForm, refresh, notify }) {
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
                <a className="button secondary" href={'#revision/' + id}>Réviser les cartes</a>
                <button type="button" className="secondary danger" onClick={() => openForm('delete_project', id)}>Supprimer</button>
            </div>
        </Panel>
        <ProjectTasks state={state} projectId={id} openForm={openForm} refresh={refresh} notify={notify} />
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
