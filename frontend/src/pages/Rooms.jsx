import { Composer } from '../components/chat/Composer';
import { MessageFlow } from '../components/chat/MessageFlow';
import { Chip, Panel } from '../components/ui';
import { agentName } from '../utils/format';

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
