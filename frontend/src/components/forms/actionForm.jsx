import { useState } from 'react';
import { action } from '../../api/client';
import { statuses, taskStatuses } from '../../utils/format';
import { localMinute, slotTimeLabel } from '../agenda/slotTime';
import { SelectField } from '../ui';
import { FlashcardChainFields } from './FlashcardChainFields';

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

function AgendaScope({ legend }) {
    return <fieldset className="agenda-scope">
        <legend>{legend}</legend>
        <label><input type="radio" name="scope" value="occurrence" defaultChecked /> Cette occurrence</label>
        <label><input type="radio" name="scope" value="following" /> Cette occurrence et les suivantes</label>
    </fieldset>;
}

function agendaArguments({ duration_minutes, ...values }) {
    if (duration_minutes !== undefined) values.duration_minutes = Number(duration_minutes);
    return values;
}

function ModelFields({ models, current }) {
    const available = Object.entries(models).filter(([, model]) => model.enabled && model.supports_tools);
    const unavailable = current && !available.some(([id]) => id === current);
    if (unavailable) {
        const existing = models[current];
        available.push([current, {
            provider: existing?.provider || 'indisponible',
            name: (existing?.name || current) + ' (indisponible)',
            connection_name: existing?.connection_name
        }]);
    }
    const config = available.find(([id]) => id === current)?.[1] || models.local;
    const [provider, setProvider] = useState(config.provider);
    const providers = Object.fromEntries(available.map(([, model]) =>
        [model.provider, model.provider === 'local' ? 'Local' : model.provider]));
    const options = Object.fromEntries(available.filter(([, model]) => model.provider === provider)
        .map(([id, model]) => [id, [model.name, model.connection_name].filter(Boolean).join(' · ')]));
    return <>
        <SelectField name="provider" label="Fournisseur" options={providers} value={provider}
            onChange={event => setProvider(event.target.value)} />
        <SelectField key={provider} name="model" label="Modèle" options={options} defaultValue={current} />
    </>;
}

export function actionForm(kind, id, state, { start, slot, projectId, card, chain, candidates, refreshCards } = {}) {
    const agent = state.agents[id];
    const project = state.projects[id];
    const [entity, occurrence] = id.split('|');
    const submit = (name, preset = {}) => args => action(name, { ...args, ...preset });

    switch (kind) {
    case 'flashcard_chain':
        return {
            title: chain ? 'Modifier la chaîne' : 'Créer une chaîne de cartes',
            deleteLabel: 'Dissoudre',
            fields: <FlashcardChainFields cards={candidates} initialIds={chain?.card_ids ?? []} />,
            success: chain ? 'Chaîne mise à jour.' : 'Chaîne créée.',
            async submit({ card_ids }) {
                await action('save_flashcard_chain', { ...(chain && { id }), card_ids: JSON.parse(card_ids) });
                refreshCards();
            },
            deleteForm: chain && {
                title: 'Dissoudre la chaîne',
                fields: <p>Les cartes redeviendront indépendantes. Leurs contenus et leurs commentaires seront conservés.</p>,
                danger: true,
                submitLabel: 'Dissoudre',
                success: 'Chaîne dissoute.',
                async submit() {
                    await action('delete_flashcard_chain', { id });
                    refreshCards();
                }
            }
        };
    case 'flashcard': {
        const projects = Object.fromEntries(Object.entries(state.projects).map(([key, item]) => [key, item.title]));
        const agents = Object.fromEntries(Object.entries(state.agents).map(([key, item]) => [key, item.name]));
        const assigned = Object.hasOwn(agents, card.agent);
        const tags = card.tags.join('\n');
        return {
            title: 'Modifier la carte',
            fields: <>
                <Field name="question" label="Question" type="textarea" value={card.question} maxLength={2000} />
                <Field name="answer" label="Réponse" type="textarea" value={card.answer} maxLength={8000} />
                <Field name="tags" label="Tags (un par ligne)" type="textarea" value={tags} />
                <SelectField name="project" label="Projet" options={{ '': 'Sans projet', ...projects }} defaultValue={card.project ?? ''} />
                <SelectField name="agent" label="Assistant attribué" defaultValue={assigned ? card.agent : ''}
                    options={assigned ? agents : { '': card.agent ? 'Assistant indisponible' : 'Attribution inconnue', ...agents }} />
            </>,
            emptyFields: ['project'],
            success: 'Carte mise à jour.',
            async submit({ question, answer, tags: updatedTags, project, agent }) {
                const changes = {};
                if (question !== card.question) changes.question = question;
                if (answer !== card.answer) changes.answer = answer;
                if (updatedTags !== tags) changes.tags = updatedTags.split('\n').map(tag => tag.trim()).filter(Boolean);
                if ((project || null) !== card.project) changes.project = project || null;
                if (agent && agent !== card.agent) changes.agent = agent;
                if (Object.keys(changes).length) {
                    await action('update_flashcard', { id, ...changes });
                    refreshCards();
                }
            }
        };
    }
    case 'delete_project':
    case 'delete_room':
    case 'delete_agent': {
        const [title, name, effect, page] = {
            delete_project: ['Supprimer le projet', project?.title, 'Ses séances, ses documents et les salons associés seront également masqués. Les tâches liées deviendront indépendantes.', 'projects'],
            delete_room: ['Supprimer le salon', state.rooms[id]?.name, 'Sa conversation sera masquée.', 'rooms'],
            delete_agent: ['Supprimer l’assistant', agent?.name, 'Ses salons seront masqués et sa clé MCP sera désactivée.']
        }[kind];
        return {
            title,
            fields: <><p>Supprimer « {name} » de l’atelier ?</p><p>{effect} Les données seront conservées.</p></>,
            danger: true,
            submitLabel: 'Supprimer',
            success: { delete_project: 'Projet supprimé.', delete_room: 'Salon supprimé.', delete_agent: 'Assistant supprimé.' }[kind],
            async submit() {
                await action(kind, { id });
                if (page) location.hash = page;
            }
        };
    }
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
    case 'task': {
        const task = state.tasks[id];
        const projects = Object.fromEntries(Object.entries(state.projects).map(([key, item]) => [key, item.title]));
        return {
            title: task ? 'Modifier la tâche' : 'Nouvelle tâche',
            emptyFields: ['notes', 'due_date', 'project'],
            fields: <>
                <Field name="title" label="Nom de la tâche" value={task?.title} />
                <Field name="notes" label="Notes" value={task?.notes} type="textarea" required={false} />
                <SelectField name="status" label="État" options={taskStatuses} defaultValue={task?.status ?? 'todo'} />
                <Field name="due_date" label="Échéance" value={task?.due_date ?? ''} type="date" required={false} />
                <SelectField name="project" label="Projet associé" options={{ '': 'Aucun', ...projects }}
                    defaultValue={task?.project ?? projectId ?? ''} />
            </>,
            submit: args => action('task', { ...args, notes: args.notes.trim(), ...(task && { id }) }),
            success: task ? 'Tâche mise à jour.' : 'Tâche créée.',
            deleteForm: task && {
                title: 'Supprimer la tâche',
                fields: <p>Supprimer « {task.title} » de la liste des tâches ?</p>,
                danger: true,
                submitLabel: 'Supprimer',
                success: 'Tâche supprimée.',
                submit: submit('delete_task', { id })
            }
        };
    }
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
                {slot.repeat !== 'once' && <AgendaScope legend="Appliquer les modifications à" />}
            </>,
            submit({ scope = 'occurrence', ...values }) {
                const changes = Object.fromEntries(Object.entries(agendaArguments(values))
                    .filter(([field, value]) => value !== slot[field]));
                return action('edit_slot', { id: slot.id, original: slot.original, scope, ...changes });
            },
            deleteForm: {
                title: 'Supprimer le créneau',
                fields: <>
                    <p>Supprimer « {slot.title} » le <time dateTime={slot.start_at ?? slot.start}>{slotTimeLabel(slot.start)}</time> ?</p>
                    {slot.repeat !== 'once' && <AgendaScope legend="Choisir les occurrences à supprimer" />}
                </>,
                danger: true,
                submitLabel: 'Supprimer',
                success: 'Suppression enregistrée.',
                submit({ scope = 'occurrence' }) {
                    return action('delete_slot', { id: slot.id, original: slot.original, scope });
                }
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
