import { useState } from 'react';

export function Composer({ target, draftKey, drafts, sendMessage, notify, label = 'Message',
    placeholder = 'Écris ton message…', maxLength = 16000 }) {
    const [text, setText] = useState(() => drafts.get(draftKey) || '');
    const [sending, setSending] = useState(false);
    const canSend = !sending && Boolean(text.trim());

    async function submit(event) {
        event.preventDefault();
        if (!canSend) return;
        setSending(true);
        try {
            await sendMessage(target, text);
            drafts.delete(draftKey);
            setText('');
        } catch (error) {
            notify(error.message);
        } finally {
            setSending(false);
        }
    }

    function handleKeyDown(event) {
        if (event.key !== 'Enter' || event.shiftKey || event.altKey || event.ctrlKey || event.metaKey) return;
        // Some input methods report key code 229 when Enter confirms composed text.
        if (event.nativeEvent.isComposing || event.nativeEvent.keyCode === 229) return;
        event.preventDefault();
        if (canSend && !event.repeat) event.currentTarget.form.requestSubmit();
    }

    return <form className="composer" onSubmit={submit}>
        <textarea aria-label={label} name="text" placeholder={placeholder} maxLength={maxLength}
            required readOnly={sending} value={text} onKeyDown={handleKeyDown} onChange={event => {
                drafts.set(draftKey, event.target.value);
                setText(event.target.value);
            }} />
        <button type="submit" disabled={!canSend}>Envoyer <span aria-hidden="true">↗</span></button>
    </form>;
}
