import { useState } from 'react';
import { post, request } from '../api/client';
import { useResource } from '../hooks/useResource';
import { Empty, Panel, Pending, Row, SelectField } from './ui';

const providers = { openai: 'OpenAI', anthropic: 'Anthropic', mistral: 'Mistral' };
const endpoint = '/api/model-connections';

function ConnectionForm({ connection, submit }) {
    return <form className="settings-fields" onSubmit={submit}>
        {!connection && <SelectField name="provider" label="Fournisseur" options={providers} />}
        <label>Nom de la connexion<input name="name" defaultValue={connection?.name} maxLength={80}
            placeholder="Ex. OpenAI · projet personnel" required /></label>
        <label>{connection ? 'Nouvelle clé API (facultatif)' : 'Clé API'}
            <input name="api_key" type="password" autoComplete="new-password" maxLength={4096} required={!connection} />
        </label>
        <button type="submit">{connection ? 'Enregistrer la connexion' : 'Ajouter la connexion'}</button>
    </form>;
}

function ModelForm({ model, submit }) {
    const stored = Boolean(model.name);
    const output = stored ? model.output : Math.min(model.max_output ?? 2048, 2048, (model.context || 2049) - 1);
    return <form className="settings-fields" onSubmit={submit}>
        <label>Fenêtre de contexte (tokens)
            <input name="context" type="number" step={1} min={2} max={16000000} defaultValue={model.context ?? ''} required />
        </label>
        <label>Limite de sortie (tokens)
            <input name="max_output" type="number" step={1} min={1} max={stored ? undefined : model.max_output ?? undefined}
                defaultValue={output} required />
        </label>
        <label>Entrée (USD par million de tokens)
            <input name="input_usd_per_million" inputMode="decimal" defaultValue={stored ? model.input_rate / 1000000 : ''} required />
        </label>
        <label>Sortie (USD par million de tokens)
            <input name="output_usd_per_million" inputMode="decimal" defaultValue={stored ? model.output_rate / 1000000 : ''} required />
        </label>
        <label className="settings-check"><input name="supports_tools" type="checkbox" defaultChecked={model.supports_tools === true}
            disabled={!stored && model.supports_tools === false} /> Compatible avec les appels d’outils</label>
        <label className="settings-check"><input name="enabled" type="checkbox"
            defaultChecked={stored ? model.enabled : model.supports_tools === true} /> Modèle actif</label>
        <button type="submit">Enregistrer le modèle</button>
    </form>;
}

function ConnectionDetails({ connection, models, saveConnection, refresh }) {
    const [available, setAvailable] = useState(null);
    const [selected, setSelected] = useState('');
    const [editing, setEditing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState({});
    const url = endpoint + '/' + encodeURIComponent(connection.id) + '/models';
    const imported = models.find(model => model.name === selected);
    const model = imported || available?.find(candidate => candidate.id === selected);
    const choices = { '': 'Choisir un modèle' };
    for (const candidate of available || []) {
        choices[candidate.id] = candidate.id + (candidate.supports_tools === false ? ' · sans appels d’outils' : '');
    }

    async function run(task) {
        setBusy(true);
        setFeedback({});
        try {
            const success = await task();
            if (success) setFeedback({ success });
        } catch (error) {
            setFeedback({ error: error.message });
        } finally {
            setBusy(false);
        }
    }

    function loadModels() {
        return run(async () => {
            setAvailable(await request(url));
            setSelected('');
        });
    }

    function updateConnection(event) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget));
        return run(async () => {
            await saveConnection({ ...values, id: connection.id });
            setEditing(false);
            setAvailable(null);
            return 'Connexion mise à jour.';
        });
    }

    function saveModel(event) {
        event.preventDefault();
        const values = new FormData(event.currentTarget);
        return run(async () => {
            await post(url, {
                ...Object.fromEntries(values),
                model: selected,
                supports_tools: values.has('supports_tools'),
                enabled: values.has('enabled')
            });
            setSelected('');
            refresh();
            return 'Modèle enregistré.';
        });
    }

    return <section className="settings-connection">
        <h3>{connection.name} · {providers[connection.provider]}</h3>
        <fieldset className="settings-fieldset" disabled={busy}>
            <div className="toolbar">
                <button type="button" onClick={loadModels}>{busy ? 'En cours…' : 'Importer les modèles'}</button>
                <button type="button" className="secondary" onClick={() => setEditing(!editing)}>
                    {editing ? 'Annuler' : 'Modifier la connexion'}
                </button>
            </div>
            {editing && <ConnectionForm connection={connection} submit={updateConnection} />}
            {available && (available.length
                ? <SelectField name="discovered_model" label="Modèles disponibles" options={choices} value={Object.hasOwn(choices, selected) ? selected : ''}
                    onChange={event => setSelected(event.target.value)} />
                : <Empty>Aucun modèle disponible pour cette connexion.</Empty>)}
            {models.map(entry => <Row key={entry.name} title={entry.name} description={entry.enabled ? 'Actif' : 'Désactivé'}
                side={<button type="button" className="secondary" onClick={() => setSelected(entry.name)}>Configurer</button>} />)}
            {model && <div>
                <h4>{selected}</h4>
                <ModelForm key={selected} model={model} submit={saveModel} />
            </div>}
        </fieldset>
        {feedback.error && <Pending error={feedback.error} />}
        {feedback.success && <p role="status">{feedback.success}</p>}
    </section>;
}

export function ModelConnections({ models, refresh }) {
    const [revision, setRevision] = useState(0);
    const { data: connections, error } = useResource(endpoint, { revision });
    const [selected, setSelected] = useState('');
    const [adding, setAdding] = useState(false);
    const [saving, setSaving] = useState(false);
    const [saveError, setSaveError] = useState('');
    const connection = connections?.find(entry => entry.id === selected) || connections?.[0];

    async function saveConnection(values) {
        const updated = await post(endpoint, values);
        setRevision(previous => previous + 1);
        refresh();
        return updated;
    }

    async function addConnection(event) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget));
        setSaving(true);
        setSaveError('');
        try {
            const created = await saveConnection(values);
            setSelected(created.id);
            setAdding(false);
        } catch (error) {
            setSaveError(error.message);
        } finally {
            setSaving(false);
        }
    }

    return <Panel title="Connexions et modèles" side={<button type="button" className="secondary" onClick={() => setAdding(!adding)}>
        {adding ? 'Annuler' : 'Ajouter une connexion'}
    </button>}>
        {(error || !connections) && <Pending error={error} />}
        {adding && <fieldset className="settings-fieldset" disabled={saving}>
            <ConnectionForm submit={addConnection} />
            {saveError && <Pending error={saveError} />}
        </fieldset>}
        {connection && <>
            <SelectField name="connection" label="Connexion" value={connection.id}
                options={Object.fromEntries(connections.map(entry => [entry.id, providers[entry.provider] + ' · ' + entry.name]))}
                onChange={event => setSelected(event.target.value)} />
            <ConnectionDetails key={connection.id} connection={connection} saveConnection={saveConnection} refresh={refresh}
                models={Object.values(models).filter(model => model.connection_id === connection.id)} />
        </>}
        {connections?.length === 0 && !adding && <Empty>Aucune connexion configurée.</Empty>}
    </Panel>;
}
