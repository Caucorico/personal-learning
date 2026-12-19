import { Composer } from '../components/chat/Composer';
import { MessageFlow } from '../components/chat/MessageFlow';
import { Chip, Panel } from '../components/ui';
import { useResource } from '../hooks/useResource';
import { agentName, modelName } from '../utils/format';

const percentage = new Intl.NumberFormat('fr-FR', { style: 'percent', maximumFractionDigits: 1 });

function RoomContext({ state, roomId, modelId }) {
    const config = state.models[modelId];
    const revision = JSON.stringify([state.eventCount, state.messages.length, modelId, config?.context, config?.output, config?.enabled]);
    const { data, error } = useResource('/api/rooms/' + encodeURIComponent(roomId) + '/context', { revision });
    const context = data?.context;
    if (error || data?.context === null) return <p className="muted mini">Contexte indisponible</p>;
    if (!context || context.model !== modelId) return <p className="muted mini">Calcul du contexte…</p>;

    const remaining = context.remaining_estimate / context.window;
    const value = (context.input_reported === undefined ? '≈ ' : '') + percentage.format(remaining);
    return <div className="room-context">
        <div>
            <strong>{value} de contexte restant</strong>
            <small>{modelName(state, modelId)} · {context.preview ? 'Estimation' : 'Dernier appel'}</small>
        </div>
        <progress className="progress" max={1} value={remaining} aria-label="Contexte restant" />
    </div>;
}

export function Rooms({ state, id, composer, openForm }) {
    const roomId = Object.hasOwn(state.rooms, id) ? id : 'general';
    const room = state.rooms[roomId];
    return <div className="grid rooms">
        <Panel title="Salons">
            <div className="roomlist">
                {Object.entries(state.rooms).map(([key, item]) =>
                    <a key={key} className={key === roomId ? 'active' : undefined} href={'#rooms/' + key}>{item.name}</a>)}
            </div>
        </Panel>
        <Panel key={roomId} title={room.name} side={<div className="toolbar">
            <Chip>{agentName(state, room.agent)}</Chip>
            {roomId !== 'general' && <button type="button" className="secondary danger"
                onClick={() => openForm('delete_room', roomId)}>Supprimer</button>}
        </div>}>
            <RoomContext state={state} roomId={roomId} modelId={state.agents[room.agent]?.model} />
            <MessageFlow state={state} messages={state.messages.filter(message => message.room === roomId)}
                empty="Commence la conversation dans ce salon." />
            <Composer target={roomId} draftKey={roomId} {...composer} />
        </Panel>
    </div>;
}
