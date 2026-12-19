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

export function MessageFlow({ state, messages, empty, live = false }) {
    const flow = useRef(null);
    const content = useRef(null);
    const following = useRef(true);

    useLayoutEffect(() => {
        const viewport = flow.current;
        const observer = new ResizeObserver(() => {
            if (following.current) viewport.scrollTop = viewport.scrollHeight;
        });
        observer.observe(content.current);
        return () => observer.disconnect();
    }, []);

    return <div className="flow" role={live ? 'log' : undefined} ref={flow} onScroll={event => {
        const { scrollHeight, scrollTop, clientHeight } = event.currentTarget;
        following.current = scrollHeight - scrollTop - clientHeight < 24;
    }}>
        <div ref={content}>
            {messages.length ? messages.map((message, index) => {
                const mine = message.author === 'user';
                const author = mine ? 'Moi' : message.author_name || agentName(state, message.author);
                const time = date(state, message.at, { dateStyle: 'short', timeStyle: 'short' });
                const delivery = message.delivery?.map(status => deliveries[status] || status).join(' / ');
                const status = message.response_error ? null : message.statusLabel;
                return <article className={mine ? 'bubble mine' : 'bubble'} key={message.id ?? index}>
                    <small>{[author, time, delivery, status].filter(Boolean).join(' · ')}</small>
                    <MessageMarkdown text={message.text} />
                    {message.response_error && <p className="warn message-response-error" role="status">{message.response_error}</p>}
                </article>;
            }) : <Empty>{empty}</Empty>}
        </div>
    </div>;
}
