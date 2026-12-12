import { Budget } from '../components/Budget';
import { ModelConnections } from '../components/ModelConnections';
import { Empty, Panel, Row } from '../components/ui';
import { modelName, usd } from '../utils/format';

export function Settings({ state, openForm, refresh }) {
    const { settings } = state;
    const preferences = Object.entries(state.profile);
    return <div className="stack">
        <div className="grid">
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
        </div>
        <ModelConnections models={state.models} refresh={refresh} />
    </div>;
}
