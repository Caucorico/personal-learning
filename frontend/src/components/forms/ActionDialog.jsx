import { useLayoutEffect, useRef, useState } from 'react';

export function ActionDialog({ form, onClose, onSaved }) {
    const dialog = useRef(null);
    const fields = useRef(null);
    const [token, setToken] = useState(null);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const currentForm = confirmDelete ? form.deleteForm : form;

    useLayoutEffect(() => {
        dialog.current.showModal();
    }, []);

    useLayoutEffect(() => {
        const cancel = confirmDelete ? dialog.current.querySelector('footer button') : null;
        (fields.current.querySelector('input, select, textarea') ?? cancel)?.focus();
    }, [token, confirmDelete]);

    async function submit(event) {
        event.preventDefault();
        if (busy || currentForm.readOnly) return;
        if (token !== null) {
            dialog.current.close();
            return;
        }
        const args = Object.fromEntries([...new FormData(event.currentTarget)]
            .filter(([name, value]) => value !== '' || currentForm.emptyFields?.includes(name)));
        setBusy(true);
        setError('');
        try {
            const result = await currentForm.submit(args);
            if (currentForm.showsToken) {
                setToken(result);
            } else {
                dialog.current.close();
                onSaved(currentForm.success);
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
                <h2 id="form-title">{token === null ? currentForm.title : 'Copier la clé MCP'}</h2>
                <button type="button" className="icon" aria-label="Fermer" disabled={busy} onClick={() => dialog.current.close()}>×</button>
            </header>
            <div id="fields" ref={fields}>
                {token === null ? currentForm.fields : <label>Clé affichée une seule fois<input readOnly value={token} /></label>}
            </div>
            <p className="form-error" role="alert">{error}</p>
            <footer>
                {currentForm.readOnly ? <button type="button" onClick={() => dialog.current.close()}>Fermer</button> : <>
                    {form.deleteForm && !confirmDelete && <button type="button" className="secondary danger" disabled={busy}
                        onClick={() => {
                            setError('');
                            setConfirmDelete(true);
                        }}>{form.deleteLabel ?? 'Supprimer'}</button>}
                    {token === null && <button type="button" className="secondary" disabled={busy} onClick={() => dialog.current.close()}>Annuler</button>}
                    <button type="submit" className={currentForm.danger ? 'danger' : undefined} disabled={busy}>
                        {token === null ? currentForm.submitLabel || 'Enregistrer' : 'Fermer'}
                    </button>
                </>}
            </footer>
        </form>
    </dialog>;
}
