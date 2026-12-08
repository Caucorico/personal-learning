import { useLayoutEffect, useRef, useState } from 'react';
import { action } from './api';
import { SelectField, statuses } from './ui';

function Field({ name, label, value = '', type = 'text', required = true }) {
    return <label>{label}{type === 'textarea'
        ? <textarea name={name} rows={4} defaultValue={value} required={required} />
        : <input name={name} type={type} defaultValue={value} required={required} />}</label>;
}

function ModelFields({ models, current }) {
    const config = models[current] || models.local;
    const [provider, setProvider] = useState(config.provider);
    const providers = Object.fromEntries(Object.values(models).map(model =>
        [model.provider, model.provider === 'local' ? 'Local' : model.provider]));
    const options = Object.fromEntries(Object.entries(models)
        .filter(([, model]) => model.provider === provider).map(([id, model]) => [id, model.name]));
    return <>
        <SelectField name="provider" label="Fournisseur" options={providers} value={provider}
            onChange={event => setProvider(event.target.value)} />
        <SelectField key={provider} name="model" label="Modèle" options={options} defaultValue={current} />
    </>;
}

export function actionForm(kind, id, state) {
    const agent = state.agents[id];
    const project = state.projects[id];
    const [entity, occurrence] = id.split('|');
    const submit = (name, preset = {}) => args => action(name, { ...args, ...preset });

    switch (kind) {
    case 'project':
        return {
            title: project ? 'Modifier le projet' : 'Nouveau projet',
            fields: <>
                <Field name="title" label="Nom du projet" value={project?.title} />
                <Field name="goal" label="Objectif" value={project?.goal} type="textarea" />
                <Field name="notes" label="Notes" value={project?.notes} type="textarea" required={false} />
            </>,
            async submit(args) {
                const result = await action('project', project ? { ...args, id } : args);
                location.hash = 'projects/' + result.project;
            }
        };
    case 'session':
        return {
            title: 'Consigner une séance',
            fields: <>
                <Field name="summary" label="Travail réalisé et suite proposée" type="textarea" />
                <Field name="lesson" label="Identifiant de leçon (facultatif)" value={occurrence} required={false} />
                <SelectField name="status" label="État" options={statuses} defaultValue="en_cours" />
            </>,
            submit: submit('session', { project: entity })
        };
    case 'agent':
        return {
            title: agent ? 'Configurer ' + agent.name : 'Nouvel assistant',
            fields: <>
                <Field name="name" label="Nom" value={agent?.name} />
                <Field name="role" label="Rôle" value={agent?.role} type="textarea" />
                <ModelFields models={state.models} current={agent?.model || state.settings.default} />
            </>,
            submit: submit('agent', agent ? { id } : {})
        };
    case 'room':
        return {
            title: 'Nouveau salon',
            fields: <>
                <Field name="name" label="Nom du salon" />
                <SelectField name="agent" label="Assistant" defaultValue="master"
                    options={Object.fromEntries(Object.entries(state.agents).map(([key, item]) => [key, item.name]))} />
            </>,
            async submit(args) {
                location.hash = 'rooms/' + await action('room', args);
            }
        };
    case 'settings':
        return {
            title: 'Réglages de l’atelier',
            fields: <>
                <Field name="cap" label="Plafond commun (USD)" value={String(state.settings.cap / 1000000)} />
                <SelectField name="period" label="Période" options={{ day: 'Jour', month: 'Mois' }} defaultValue={state.settings.period} />
                <ModelFields models={state.models} current={state.settings.default} />
            </>,
            submit: args => action('settings', { ...args, default: args.model })
        };
    case 'reconcile':
        return {
            title: 'Rapprocher la dépense',
            fields: <>
                <p>Reporte le montant confirmé par ton fournisseur pour cet appel, en USD.</p>
                <Field name="amount" label="Montant confirmé" />
            </>,
            submit: submit('reconcile', { id })
        };
    case 'preference':
        return {
            title: 'Préférence durable',
            fields: <><Field name="key" label="Sujet" /><Field name="value" label="Préférence" type="textarea" /></>,
            submit: submit('preference')
        };
    case 'slot':
        return {
            title: 'Nouveau créneau',
            fields: <>
                <Field name="title" label="Activité" />
                <Field name="start" label={'Début · ' + state.timezone} type="datetime-local" />
                <SelectField name="repeat" label="Répétition" options={{ once: 'Une seule fois', daily: 'Tous les jours', weekly: 'Chaque semaine' }} />
                <SelectField name="project" label="Projet" options={{
                    '': 'Aucun',
                    ...Object.fromEntries(Object.entries(state.projects).map(([key, item]) => [key, item.title]))
                }} />
            </>,
            submit: submit('slot')
        };
    case 'postpone':
        return {
            title: 'Reporter cette occurrence',
            fields: <Field name="start" label="Nouvel horaire" value={occurrence} type="datetime-local" />,
            submit: submit('postpone', { id: entity, original: occurrence })
        };
    case 'token':
        return {
            title: 'Clé MCP de ' + agent.name,
            fields: <p>Générer une clé remplace la clé MCP précédente de cet agent.</p>,
            submit: submit('token', { agent: id }),
            showsToken: true
        };
    }
}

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
        if (busy) return;
        if (token !== null) {
            dialog.current.close();
            return;
        }
        const args = Object.fromEntries([...new FormData(event.currentTarget)].filter(([, value]) => value !== ''));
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
                {token === null && <button type="button" className="secondary" disabled={busy} onClick={() => dialog.current.close()}>Annuler</button>}
                <button type="submit" disabled={busy}>{token === null ? 'Enregistrer' : 'Fermer'}</button>
            </footer>
        </form>
    </dialog>;
}
