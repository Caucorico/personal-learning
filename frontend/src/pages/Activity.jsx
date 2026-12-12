import { Budget } from '../components/Budget';
import { EventJournal } from '../components/activity/EventJournal';
import { Usage } from '../components/activity/Usage';
import { Chip, Empty, Panel, Row } from '../components/ui';
import { agentName, date, fmt, modelName, usd } from '../utils/format';

const missionStatus = { open: 'En cours', done: 'Terminée', failed: 'Échec', cancelled: 'Annulée' };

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

export function Activity({ state, search, openForm, period, setPeriod }) {
    const revision = JSON.stringify([state.eventCount, state.budget, state.context, state.holds, state.now.slice(0, 10)]);
    const missions = Object.entries(state.missions || {}).filter(([, mission]) => mission.model);
    const visibleMissions = [...missions.filter(([, mission]) => mission.status === 'open'),
        ...missions.filter(([, mission]) => mission.status !== 'open').slice(-5).reverse()];
    return <div className="stack">
        <div className="grid">
            <Panel title="Budget de la période"><Budget state={state} /></Panel>
            <Panel title="Contexte du Master"><Context state={state} /></Panel>
        </div>
        {visibleMissions.length > 0 && <Panel title="Missions déléguées">
            {visibleMissions.map(([id, mission]) => <Row key={id}
                title={mission.prompt.length > 160 ? mission.prompt.slice(0, 157) + '…' : mission.prompt}
                description={<>
                    {[modelName(state, mission.model), state.projects[mission.project]?.title].filter(Boolean).join(' · ')}
                    {mission.model_reason && <><br /><b>Justification du choix</b> {mission.model_reason}</>}
                </>}
                side={<Chip>{missionStatus[mission.status] || mission.status}</Chip>} />)}
        </Panel>}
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
