import { MessageFlow } from '../components/chat/MessageFlow';
import { Chip, Panel, Pending } from '../components/ui';
import { useResource } from '../hooks/useResource';

export function Telegram({ state }) {
    const { data, error } = useResource('/api/telegram', { interval: 3000, fingerprint: JSON.stringify });
    return <Panel title="Conversation privée" side={<Chip>Lecture seule</Chip>}>
        {(error || !data) && <Pending error={error} />}
        {data && <MessageFlow state={state} messages={data} empty="Aucun échange avec le Master sur Telegram." />}
    </Panel>;
}
