import { useLayoutEffect, useRef, useState } from 'react';

export function ActionDialog({ form, onClose, onSaved }) {
    const dialog = useRef(null);
    const fields = useRef(null);
    const [token, setToken] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    useLayoutEffect(() => {
        dialog.current.showModal();
    }, []);

    useLayoutEffect(() => {
        fields.current.querySelector('input, select, textarea')?.focus();
    }, [token]);

    async function submit(event) {
        event.preventDefault();
        if (busy || form.readOnly) return;
        if (token !== null) {
            dialog.current.close();
            return;
        }
        const args = Object.fromEntries([...new FormData(event.currentTarget)]
            .filter(([name, value]) => value !== '' || form.emptyFields?.includes(name)));
        setBusy(true);
        setError('');
        try {
            const result = await form.submit(args);
            if (form.showsToken) {
                setToken(result);
            } else {
                dialog.current.close();
                onSaved();
            }
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <dialog id="dialog" ref={dialog} aria-labelledby="form-title" onClose={onClose}
        onCancel={event => { if (busy) event.preventDefault(); }}>
        <form id="form" onSubmit={submit}>
            <header>
                <h2 id="form-title">{token === null ? form.title : 'Copier la clé MCP'}</h2>
                <button type="button" className="icon" aria-label="Fermer" disabled={busy} onClick={() => dialog.current.close()}>×</button>
            </header>
            <div id="fields" ref={fields}>
                {token === null ? form.fields : <label>Clé affichée une seule fois<input readOnly value={token} /></label>}
            </div>
            <p className="form-error" role="alert">{error}</p>
            <footer>
                {form.readOnly ? <button type="button" onClick={() => dialog.current.close()}>Fermer</button> : <>
                    {token === null && <button type="button" className="secondary" disabled={busy} onClick={() => dialog.current.close()}>Annuler</button>}
                    <button type="submit" disabled={busy}>{token === null ? 'Enregistrer' : 'Fermer'}</button>
                </>}
            </footer>
        </form>
    </dialog>;
}
