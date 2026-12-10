import { Composer } from '../components/chat/Composer';
import { MessageFlow } from '../components/chat/MessageFlow';
import { Chip, Panel } from '../components/ui';
import { agentName } from '../utils/format';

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
            <MessageFlow state={state} messages={state.messages.filter(message => message.room === roomId)}
                empty="Commence la conversation dans ce salon." />
            <Composer room={roomId} draftKey={roomId} {...composer} />
        </Panel>
    </div>;
}
