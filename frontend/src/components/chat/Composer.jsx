import { useState } from 'react';

export function Composer({ room, draftKey, drafts, sendMessage, notify }) {
    const [text, setText] = useState(() => drafts.get(draftKey) || '');
    const [sending, setSending] = useState(false);

    async function submit(event) {
        event.preventDefault();
        if (sending) return;
        setSending(true);
        try {
            await sendMessage(room, text);
            drafts.delete(draftKey);
            setText('');
        } catch (error) {
            notify(error.message);
        } finally {
            setSending(false);
        }
    }

    return <form className="composer" onSubmit={submit}>
        <textarea aria-label="Message" name="text" placeholder="Écris ton message…" maxLength={16000}
            required readOnly={sending} value={text} onChange={event => {
                drafts.set(draftKey, event.target.value);
                setText(event.target.value);
            }} />
        <button type="submit" disabled={sending}>Envoyer <span aria-hidden="true">↗</span></button>
    </form>;
}
