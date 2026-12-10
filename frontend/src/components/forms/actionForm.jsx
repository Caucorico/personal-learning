import { useState } from 'react';
import { action } from '../../api/client';
import { statuses } from '../../utils/format';
import { localMinute, slotTimeLabel } from '../agenda/slotTime';
import { SelectField } from '../ui';

function Field({ name, label, value = '', type = 'text', required = true, ...attributes }) {
    return <label>{label}{type === 'textarea'
        ? <textarea name={name} rows={4} defaultValue={value} required={required} {...attributes} />
        : <input name={name} type={type} defaultValue={value} required={required} {...attributes} />}</label>;
}

function AgendaFields({ timezone, values }) {
    return <>
        <Field name="title" label="Activité" value={values.title} maxLength={180} />
        <Field name="description" label="Description" value={values.description} type="textarea" required={false} maxLength={4000} />
        <Field name="start" label={'Début · ' + timezone} value={values.start} type="datetime-local" min={localMinute(timezone)} />
        <Field name="duration_minutes" label="Durée (en minutes)" value={values.duration_minutes ?? ''} type="number"
            min={1} max={525600} step={1} placeholder="Non renseignée" required={values.duration_minutes != null} />
        <Field name="color" label="Couleur" value={values.color ?? '#dfead7'} type="color" />
    </>;
}

function agendaArguments({ duration_minutes, ...values }) {
    if (duration_minutes !== undefined) values.duration_minutes = Number(duration_minutes);
    return values;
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

export function actionForm(kind, id, state, { start, slot } = {}) {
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
                <AgendaFields timezone={state.timezone} values={{ start, duration_minutes: 30 }} />
                <SelectField name="repeat" label="Répétition" options={{ once: 'Une seule fois', daily: 'Tous les jours', weekly: 'Chaque semaine' }} />
                <SelectField name="project" label="Projet" options={{
                    '': 'Aucun',
                    ...Object.fromEntries(Object.entries(state.projects).map(([key, item]) => [key, item.title]))
                }} />
            </>,
            submit: args => action('slot', agendaArguments(args))
        };
    case 'edit-slot': {
        if (slot.start < localMinute(state.timezone)) {
            return {
                title: slot.title,
                readOnly: true,
                fields: <>
                    <p><time dateTime={slot.start_at ?? slot.start}>{slotTimeLabel(slot.start_at ?? slot.start)}</time></p>
                    {slot.end && <p>Fin <time dateTime={slot.end}>{slotTimeLabel(slot.end)}</time> · {slot.duration_minutes} min</p>}
                    {slot.description && <p className="prose">{slot.description}</p>}
                    <p className="muted mini">Créneau passé · Lecture seule</p>
                </>
            };
        }
        return {
            title: 'Modifier le créneau',
            emptyFields: ['description'],
            fields: <>
                <AgendaFields timezone={state.timezone} values={slot} />
                {slot.repeat !== 'once' && <fieldset className="agenda-scope">
                    <legend>Appliquer les modifications à</legend>
                    <label><input type="radio" name="scope" value="occurrence" defaultChecked /> Cette occurrence</label>
                    <label><input type="radio" name="scope" value="following" /> Cette occurrence et les suivantes</label>
                </fieldset>}
            </>,
            submit({ scope = 'occurrence', ...values }) {
                const changes = Object.fromEntries(Object.entries(agendaArguments(values))
                    .filter(([field, value]) => value !== slot[field]));
                return action('edit_slot', { id: slot.id, original: slot.original, scope, ...changes });
            }
        };
    }
    case 'token':
        return {
            title: 'Clé MCP de ' + agent.name,
            fields: <p>Générer une clé remplace la clé MCP précédente de cet agent.</p>,
            submit: submit('token', { agent: id }),
            showsToken: true
        };
    }
}
