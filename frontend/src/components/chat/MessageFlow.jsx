import { useLayoutEffect, useRef } from 'react';
import { agentName, date } from '../../utils/format';
import { Empty } from '../ui';
import { MessageMarkdown } from './MessageMarkdown';

const deliveries = {
    queued: 'En attente',
    sending: 'En cours d’envoi',
    sent: 'Accepté par Telegram',
    failed: 'Refusé',
    unknown: 'Envoi non confirmé'
};

export function MessageFlow({ state, messages, empty }) {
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
                <MessageMarkdown text={message.text} />
            </article>;
        }) : <Empty>{empty}</Empty>}
    </div>;
}
