import { Chip } from '../components/ui';
import { modelName } from '../utils/format';

export function Agents({ state, openForm }) {
    return <div className="cards">
        {Object.entries(state.agents).map(([id, agent]) => <section className="panel" key={id}>
            <div className="meta"><span className="avatar">{agent.name.slice(0, 1)}</span><h2>{agent.name}</h2></div>
            <p>{agent.role}</p>
            <div><Chip>{modelName(state, agent.model)}</Chip></div>
            <div className="toolbar">
                <button type="button" className="secondary" onClick={() => openForm('agent', id)}>Configurer</button>
                <button type="button" className="secondary" onClick={() => openForm('token', id)}>Clé MCP</button>
                {id !== 'master' && <button type="button" className="secondary danger"
                    onClick={() => openForm('delete_agent', id)}>Supprimer</button>}
            </div>
        </section>)}
    </div>;
}
