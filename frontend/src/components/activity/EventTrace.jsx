import { Fragment, useEffect, useState } from 'react';
import { request } from '../../api/client';

function readableJson(value) {
    if (typeof value === 'string') {
        try { value = JSON.parse(value); } catch { return value; }
    }
    return JSON.stringify(value, null, 2);
}

function ModelTrace({ trace }) {
    let prompt = trace.pending ? 'Préparation de la requête…' : 'Requête indisponible.';
    if (trace.request !== null) {
        try {
            const payload = JSON.parse(trace.request);
            const messages = (payload.input ?? payload.messages ?? []).map(item =>
                typeof item.content === 'string' ? item.role + '\n' + readableJson(item.content) : readableJson(item));
            prompt = [payload.instructions ?? payload.system, ...messages].join('\n\n');
        } catch {
            prompt = trace.request;
        }
    }

    let response = readableJson(trace.response);
    if (trace.response === null) {
        response = trace.pending ? 'En attente de la réponse…' : 'Aucune réponse enregistrée.';
    } else if (trace.response === '') {
        response = 'Le fournisseur a renvoyé un corps vide.';
    }
    return <>
        <h3>Prompt</h3><pre>{prompt}</pre>
        {trace.request !== null && <details><summary>Requête complète (JSON)</summary><pre>{trace.request}</pre></details>}
        <h3>Réponse complète</h3>
        {trace.error && <p>{trace.error}</p>}
        <pre>{response}</pre>
        {trace.response && <details><summary>Corps brut reçu</summary><pre>{trace.response}</pre></details>}
    </>;
}

export function EventTrace({ id, open, collapsible }) {
    const [expanded, setExpanded] = useState(false);
    const [showDecisions, setShowDecisions] = useState(false);
    const [trace, setTrace] = useState(null);
    const [error, setError] = useState('');
    const pending = trace === null || trace.pending === true;
    const visible = open && (!collapsible || expanded || showDecisions);

    useEffect(() => {
        if (!visible || !pending) return;
        const controller = new AbortController();
        const { signal } = controller;
        let timer;

        async function load() {
            try {
                const data = await request('/api/events/' + id + '/trace', { signal });
                if (signal.aborted) return;
                setTrace(data);
                if (data.pending) timer = setTimeout(load, 2500);
            } catch (failure) {
                if (!signal.aborted) setError(failure.message);
            }
        }

        setError('');
        load();
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [id, visible, pending]);

    const failure = error && <p className="warn">{error} Referme puis rouvre {collapsible ? 'ce bloc' : 'cet événement'} pour réessayer.</p>;
    const toggle = setOpen => event => {
        if (event.target === event.currentTarget) setOpen(event.currentTarget.open);
    };
    const content = <>
        {failure}
        {trace ? (trace.kind === 'ia' ? <ModelTrace trace={trace} /> : <>
            <h3>Arguments</h3><pre>{JSON.stringify(trace.arguments, null, 2)}</pre>
            <h3>Réponse de l’outil</h3><pre>{JSON.stringify(trace.response, null, 2)}</pre>
        </>) : !error && 'Chargement de l’appel…'}
    </>;

    return <div className="journal-trace" aria-live="polite">
        {collapsible ? <>
            <details onToggle={toggle(setShowDecisions)}>
                <summary>Décisions (JSON)</summary>
                {failure}
                {trace?.decisions?.length ? trace.decisions.map((decision, index) => <Fragment key={index}>
                    <h3>{decision.label}</h3>
                    {decision.error && <p className="warn">{decision.error}</p>}
                    {decision.arguments != null && <pre>{JSON.stringify(decision.arguments, null, 2)}</pre>}
                </Fragment>) : !error && <p>{pending ? 'En attente de la réponse…' : 'Aucune décision identifiable.'}</p>}
            </details>
            <details onToggle={toggle(setExpanded)}>
                <summary>Prompt et réponse</summary>
                {content}
            </details>
        </> : content}
    </div>;
}
