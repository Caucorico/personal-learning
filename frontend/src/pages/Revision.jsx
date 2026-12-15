import { useEffect, useRef, useState } from 'react';
import { action } from '../api/client';
import { Chip, Empty, Panel, Pending } from '../components/ui';
import { useResource } from '../hooks/useResource';
import { date } from '../utils/format';
import '../styles/revision.css';

const ratings = { echec: 'Échec', difficile: 'Difficile', bien: 'Bien', facile: 'Facile' };
const queues = { algorithm: 'Révision algorithmique', ai: 'Révision IA' };
const withoutProject = '__none__';
const formatDate = (state, value) => date(state, value, { dateStyle: 'medium', timeStyle: 'short' });
const displayPercent = new Intl.NumberFormat('fr-FR', { style: 'percent' });

export function Revision({ state, initialProject }) {
    const [queue, setQueue] = useState('algorithm');
    const [project, setProject] = useState(initialProject || '');
    const [tag, setTag] = useState('');
    const [revision, setRevision] = useState(0);
    const [savedCards, setSavedCards] = useState({});
    const [grading, setGrading] = useState(false);
    const [notice, setNotice] = useState('');
    const [reviewError, setReviewError] = useState('');
    const { data, error } = useResource('/api/flashcards', { interval: 10000, revision });

    async function grade(card, rating) {
        setGrading(true);
        setReviewError('');
        setNotice('');
        try {
            const reviewed = await action('review_flashcard', {
                id: card.id, rating, queue, review_count: card.review_count, card_version: card.card_version
            });
            setSavedCards(previous => ({ ...previous, [card.id]: reviewed }));
            setNotice(`Carte évaluée « ${ratings[rating]} ». Prochaine révision algorithmique le ${formatDate(state, reviewed.due_at)}.`);
        } catch (error) {
            setReviewError(error.message);
        } finally {
            setRevision(value => value + 1);
            setGrading(false);
        }
    }

    if (!data) return <Pending error={error}>Chargement des cartes…</Pending>;
    const cards = data.cards.map(card => savedCards[card.id]?.review_count > card.review_count ? savedCards[card.id] : card)
        .sort((a, b) => a.due_at.localeCompare(b.due_at));
    const tags = [...new Set(cards.flatMap(card => card.tags))].sort((a, b) => a.localeCompare(b, 'fr'));
    const selectedTag = tags.includes(tag) ? tag : '';
    const filtered = cards.filter(card => (!project || (card.project ?? withoutProject) === project)
        && (!selectedTag || card.tags.includes(selectedTag)));
    const selectedByAI = filtered.filter(card => card.ai_review)
        .sort((a, b) => a.ai_review.added_at.localeCompare(b.ai_review.added_at));
    const pending = {
        algorithm: filtered.filter(card => card.due),
        ai: selectedByAI.filter(card => !card.ai_review.reviewed_at)
    };
    const shown = queue === 'ai' ? selectedByAI : filtered;
    const current = pending[queue][0];
    let empty = 'Les cartes créées par le Master et les assistants apparaîtront ici.';
    if (queue === 'ai') {
        empty = selectedByAI.length ? 'La sélection IA du jour est terminée.' : 'Aucune carte sélectionnée par l’IA pour ces filtres aujourd’hui.';
    } else if (shown.length) {
        empty = `Prochaine carte à réviser le ${formatDate(state, shown[0].due_at)}.`;
    } else if (cards.length) {
        empty = 'Aucune carte pour ces filtres.';
    }

    function moveTab(event) {
        const next = {
            ArrowLeft: queue === 'algorithm' ? 'ai' : 'algorithm',
            ArrowRight: queue === 'algorithm' ? 'ai' : 'algorithm',
            Home: 'algorithm',
            End: 'ai'
        }[event.key];
        if (!next) return;
        event.preventDefault();
        setQueue(next);
        event.currentTarget.querySelector('#revision-tab-' + next).focus();
    }

    return <div className="stack">
        <div className="revision-tabs" role="tablist" aria-label="Files de révision" onKeyDown={moveTab}>
            {Object.entries(queues).map(([id, label]) => <button key={id} type="button" className="secondary"
                role="tab" id={'revision-tab-' + id} aria-selected={queue === id} aria-controls={'revision-view-' + id}
                tabIndex={queue === id ? 0 : -1} onClick={() => setQueue(id)}>
                {label}<span aria-hidden="true">{pending[id].length}</span>
            </button>)}
        </div>
        {cards.length > 0 && <div className="revision-filters">
            <label>Projet
                <select value={project} onChange={event => setProject(event.target.value)} disabled={grading}>
                    <option value="">Tous les projets</option>
                    <option value={withoutProject}>Sans projet</option>
                    {Object.entries(state.projects).map(([id, item]) => <option key={id} value={id}>{item.title}</option>)}
                </select>
            </label>
            <label>Tag
                <select value={selectedTag} onChange={event => setTag(event.target.value)} disabled={grading}>
                    <option value="">Tous les tags</option>
                    {tags.map(item => <option key={item} value={item}>{item}</option>)}
                </select>
            </label>
        </div>}
        {(reviewError || error) && <Pending error={reviewError || error} />}
        {Object.keys(queues).map(id => <div key={id} id={'revision-view-' + id} role="tabpanel"
            aria-labelledby={'revision-tab-' + id} hidden={id !== queue} className={id === queue ? 'stack' : undefined}>
            {id === queue && <>
                <Panel title={queue === 'ai' ? 'Sélection du jour' : 'Cartes à réviser'}
                    side={queue === 'algorithm' && <Chip>Seuil FSRS‑7 {displayPercent.format(data.target_retention)}</Chip>}>
                    {current ? <ReviewCard key={current.id + '/' + current.card_version + '/' + current.review_count}
                        card={current} state={state} grade={grade} grading={grading} showReason={queue === 'ai'} />
                        : <Empty>{empty}</Empty>}
                    <p className="revision-notice" role="status">{notice}</p>
                </Panel>
                {shown.length > 0 && <RevisionResults cards={shown} state={state} showReason={queue === 'ai'} />}
            </>}
        </div>)}
    </div>;
}

function RevisionResults({ cards, state, showReason }) {
    return <Panel title="Cartes et résultats" side={<Chip>{cards.length}</Chip>}>
        {cards.map(card => <details className="revision-result" key={card.id}>
            <summary>{card.question}</summary>
            <CardLabels card={card} state={state} />
            {showReason && <ReviewReason card={card} state={state} />}
            <dl className="revision-ratings">
                {Object.entries(ratings).map(([rating, label]) => <div key={rating}>
                    <dt>{label}</dt>
                    <dd>{card.ratings[rating]}</dd>
                </div>)}
            </dl>
            <p className="muted">{card.last_rating
                ? `Dernière note « ${ratings[card.last_rating]} » le ${formatDate(state, card.last_reviewed_at)}`
                : 'Jamais révisée'}</p>
            {card.difficulty !== null && <p className="muted">
                Difficulté estimée {card.difficulty.toLocaleString('fr-FR', { maximumFractionDigits: 1 })}/10
            </p>}
            <p className="muted">Prochaine révision algorithmique {card.due ? 'disponible' : `le ${formatDate(state, card.due_at)}`}</p>
            {showReason && card.ai_review.reviewed_at && <p className="muted">Sélection IA révisée aujourd’hui</p>}
        </details>)}
    </Panel>;
}

function CardLabels({ card, state }) {
    return <div className="revision-labels">
        <span className="muted">{state.projects[card.project]?.title || 'Sans projet'}</span>
        {card.tags.map(tag => <Chip key={tag}>{tag}</Chip>)}
        {card.recall_probability !== null && <Chip>Rappel estimé {displayPercent.format(card.recall_probability)}</Chip>}
    </div>;
}

function ReviewReason({ card, state }) {
    const selection = card.ai_review;
    const author = state.agents[selection.agent]?.name || 'Assistant';
    return <p className="revision-reason"><strong>{author}</strong> · {selection.reason}</p>;
}

function ReviewCard({ card, state, grade, grading, showReason }) {
    const [revealed, setRevealed] = useState(false);
    const answer = useRef(null);
    useEffect(() => {
        if (revealed) answer.current?.focus();
    }, [revealed]);

    return <article className="revision-card" aria-busy={grading}>
        <CardLabels card={card} state={state} />
        {showReason && <ReviewReason card={card} state={state} />}
        <h3 className="revision-question">{card.question}</h3>
        {revealed ? <>
            <div className="revision-answer" tabIndex={-1} ref={answer}>
                <h4>Réponse</h4>
                <p className="prose">{card.answer}</p>
            </div>
            <div className="revision-grade" role="group" aria-label="Évaluer le rappel">
                {Object.entries(ratings).map(([rating, label]) =>
                    <button className={rating === 'echec' ? 'secondary danger' : rating === 'difficile' ? 'secondary' : undefined}
                        key={rating} type="button" disabled={grading} onClick={() => grade(card, rating)}>{label}</button>)}
            </div>
        </> : <button type="button" disabled={grading} onClick={() => setRevealed(true)}>Afficher la réponse</button>}
    </article>;
}
