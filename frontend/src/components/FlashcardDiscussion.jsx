import { useEffect, useId, useRef, useState } from 'react';
import { action } from '../api/client';
import { useResource } from '../hooks/useResource';
import { Composer } from './chat/Composer';
import { MessageFlow } from './chat/MessageFlow';
import { MessageMarkdown } from './chat/MessageMarkdown';
import { Pending } from './ui';

const statuses = {
    queued: 'En attente de réponse',
    running: 'En cours de traitement',
    failed: 'Échec de la réponse',
    interrupted: 'Réponse interrompue',
    cancelled: 'Commentaire annulé',
    done: 'Aucune réponse'
};

export function FlashcardDiscussion({ state, card, attached, drafts, requests, onClose, refreshCards }) {
    const [revision, setRevision] = useState(0);
    const [sendError, setSendError] = useState('');
    const title = useRef(null);
    const titleId = useId();
    const { data, error } = useResource('/api/flashcards/' + encodeURIComponent(card.id) + '/discussion', {
        interval: 3000, revision
    });
    const messageCount = data?.messages.length;
    const deleted = data?.deleted;

    useEffect(() => { title.current.focus(); }, []);
    useEffect(() => {
        if (messageCount || deleted) refreshCards();
    }, [messageCount, deleted, refreshCards]);

    async function sendComment(id, text) {
        setSendError('');
        const key = id + '|' + text;
        if (!requests.has(key)) requests.set(key, crypto.randomUUID());
        await action('comment_flashcard', { id, text, request_id: requests.get(key) });
        requests.delete(key);
        setRevision(value => value + 1);
    }

    return <section className="revision-discussion" aria-labelledby={titleId}>
        <div className="revision-discussion-header">
            <h3 id={titleId} tabIndex={-1} ref={title}>Discussion sur la carte</h3>
            <button type="button" className="secondary" onClick={onClose}>Fermer</button>
        </div>
        {!attached && <div className="revision-discussion-question"><MessageMarkdown text={card.question} /></div>}
        {(error || !data) && <Pending error={error}>Chargement de la discussion…</Pending>}
        {data && <>
            <p className="muted">{deleted ? 'Carte supprimée' : 'Destinataire · ' + data.recipient}</p>
            {messageCount > 0 && <MessageFlow state={state} live messages={data.messages.map(message =>
                ({ ...message, statusLabel: statuses[message.status] }))} />}
            {!deleted && <Composer target={card.id} draftKey={'flashcard/' + card.id} drafts={drafts}
                sendMessage={sendComment} notify={setSendError} label="Commentaire"
                placeholder="Demande une correction ou une suppression…" maxLength={4000} />}
            {sendError && <Pending error={sendError} />}
        </>}
    </section>;
}
