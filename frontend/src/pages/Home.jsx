import { Budget } from '../components/Budget';
import { Slots } from '../components/Slots';
import { Composer } from '../components/chat/Composer';
import { CardLink, Chip, Empty, Link, Panel, Row } from '../components/ui';
import { agentName, date, modelName } from '../utils/format';

export function Home({ state, composer }) {
    return <div className="grid">
        <div className="stack">
            <section className="panel compose">
                <div className="meta">
                    <span className="avatar">M</span><strong>{agentName(state, 'master')}</strong>
                    <Chip>{modelName(state, state.agents.master.model)}</Chip>
                </div>
                <h2>Parler au Master</h2>
                <Composer target="general" draftKey="home" {...composer} />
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
