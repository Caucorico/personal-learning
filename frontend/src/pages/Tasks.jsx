import { useState } from 'react';
import { action } from '../api/client';
import { Chip, Empty, Link, Panel } from '../components/ui';
import { date, taskStatuses } from '../utils/format';

function TaskRow({ id, task, state, openForm, refresh, notify, inProject }) {
    const [busy, setBusy] = useState(false);
    const done = task.status === 'done';
    const statusAction = done ? 'Remettre à faire' : 'Marquer terminée';
    const project = state.projects[task.project];

    async function changeStatus() {
        setBusy(true);
        try {
            await action('task', { id, status: done ? 'todo' : 'done' });
            refresh();
            notify(done ? 'Tâche remise à faire.' : 'Tâche terminée.');
        } catch (error) {
            notify(error.message);
        } finally {
            setBusy(false);
        }
    }

    return <div className="row task-row">
        <div>
            <strong>{task.title}</strong>
            {inProject && <Chip>{taskStatuses[task.status]}</Chip>}
            {task.due_date && <small className="task-date">Échéance le <time dateTime={task.due_date}>
                {date(state, task.due_date, { timeZone: 'UTC', day: 'numeric', month: 'long', year: 'numeric' })}
            </time></small>}
            {!inProject && project && <div><Link to={'projects/' + task.project}>{project.title}</Link></div>}
            {task.notes && <p className="prose">{task.notes}</p>}
        </div>
        <div className="task-actions">
            <button type="button" className="secondary" disabled={busy} onClick={changeStatus}
                aria-label={statusAction + ' · ' + task.title}>{statusAction}</button>
            <button type="button" className="secondary" onClick={() => openForm('task', id)}
                aria-label={'Modifier · ' + task.title}>Modifier</button>
        </div>
    </div>;
}

function TaskList({ rows, empty, ...props }) {
    const byStatusAndDueDate = ([, first], [, second]) =>
        Number(first.status === 'done') - Number(second.status === 'done')
        || (first.due_date ?? '9999-99-99').localeCompare(second.due_date ?? '9999-99-99');
    return rows.length
        ? [...rows].sort(byStatusAndDueDate).map(([id, task]) => <TaskRow key={id} id={id} task={task} {...props} />)
        : <Empty>{empty}</Empty>;
}

export function Tasks({ state, ...props }) {
    const rows = Object.entries(state.tasks);
    return <div className="stack">
        <Panel title="À faire">
            <TaskList rows={rows.filter(([, task]) => task.status === 'todo')} empty="Aucune tâche à faire."
                state={state} {...props} />
        </Panel>
        <Panel title="Terminées">
            <TaskList rows={rows.filter(([, task]) => task.status === 'done')} empty="Aucune tâche terminée."
                state={state} {...props} />
        </Panel>
    </div>;
}

export function ProjectTasks({ state, projectId, openForm, ...props }) {
    const rows = Object.entries(state.tasks).filter(([, task]) => task.project === projectId);
    return <Panel title="Tâches" side={<button type="button" className="secondary"
        onClick={() => openForm('task', '', { projectId })}>＋ Nouvelle tâche</button>}>
        <TaskList rows={rows} empty="Aucune tâche rattachée à ce projet." state={state} openForm={openForm} inProject {...props} />
    </Panel>;
}
