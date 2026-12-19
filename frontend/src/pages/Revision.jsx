import { useCallback, useRef, useState } from 'react';
import { FlashcardDiscussion } from '../components/FlashcardDiscussion';
import { ReviewSession, ratings } from '../components/ReviewSession';
import { MarkdownLabel, MessageMarkdown } from '../components/chat/MessageMarkdown';
import { Chip, Empty, Panel, Pending } from '../components/ui';
import { useResource } from '../hooks/useResource';
import { date } from '../utils/format';
import '../styles/revision.css';

const queues = { algorithm: 'Révision algorithmique', ai: 'Révision IA' };
const withoutProject = '__none__';
const formatDate = (state, value) => date(state, value, { dateStyle: 'medium', timeStyle: 'short' });
const displayPercent = new Intl.NumberFormat('fr-FR', { style: 'percent' });

export function Revision({ state, initialProject, openForm, drafts }) {
    const [queue, setQueue] = useState('algorithm');
    const [projectIds, setProjectIds] = useState(() => initialProject ? [initialProject] : []);
    const [tagIds, setTagIds] = useState([]);
    const [revision, setRevision] = useState(0);
    const [savedReviews, setSavedReviews] = useState({});
    const [session, setSession] = useState(false);
    const [discussion, setDiscussion] = useState(null);
    const activeTab = useRef(null);
    const startButton = useRef(null);
    const discussionButton = useRef(null);
    const commentRequests = useRef(new Map());
    const { data, error } = useResource('/api/flashcards', { interval: 10000, revision });
    const refreshCards = useCallback(() => setRevision(value => value + 1), []);

    function openDiscussion(card, button) {
        if (discussion?.id === card.id) {
            closeDiscussion();
            return;
        }
        discussionButton.current = button;
        setDiscussion(card);
    }

    function closeDiscussion() {
        setDiscussion(null);
        discussionButton.current?.focus();
    }

    function closeSession() {
        setSession(false);
        (startButton.current ?? activeTab.current)?.focus();
    }

    const edit = card => openForm('flashcard', card.id, { card, refreshCards });
    const recordReview = item => setSavedReviews(previous => ({ ...previous, [item.id]: item }));

    if (!data) return <Pending error={error}>Chargement des cartes…</Pending>;
    function latestReview(item) {
        const saved = savedReviews[item.id];
        if (saved?.review_count > item.review_count && saved.card_version === item.card_version) {
            const { due, due_at, ai_review, review_count, ratings, last_rating, last_reviewed_at, recall_probability, difficulty } = saved;
            return { ...item, due, due_at, ai_review, review_count, ratings, last_rating, last_reviewed_at, recall_probability, difficulty };
        }
        return item;
    }
    const cards = data.cards.map(latestReview);
    const byId = new Map(cards.map(card => [card.id, card]));
    const chains = (data.chains ?? []).map(latestReview).map(chain =>
        ({ ...chain, cards: chain.card_ids.map(id => byId.get(id)) }));
    const chainedIds = new Set(chains.flatMap(chain => chain.card_ids));
    const independent = cards.filter(card => !chainedIds.has(card.id));
    const units = [...independent.map(card => ({ ...card, cards: [card] })), ...chains]
        .sort((a, b) => a.due_at.localeCompare(b.due_at));
    const projects = [[withoutProject, 'Sans projet'], ...Object.entries(state.projects).map(([id, project]) => [id, project.title])];
    const tags = [...new Set(cards.flatMap(card => card.tags))].sort((a, b) => a.localeCompare(b, 'fr'));
    const selectedProjects = projectIds.filter(id => id === withoutProject || Object.hasOwn(state.projects, id));
    const selectedTags = tagIds.filter(tag => tags.includes(tag));
    const filtered = units.filter(unit => unit.cards.some(card =>
        (!selectedProjects.length || selectedProjects.includes(card.project ?? withoutProject))
        && (!selectedTags.length || card.tags.some(tag => selectedTags.includes(tag)))));
    const selectedByAI = units.filter(unit => unit.ai_review)
        .sort((a, b) => a.ai_review.added_at.localeCompare(b.ai_review.added_at));
    const pending = {
        algorithm: filtered.filter(card => card.due),
        ai: selectedByAI.filter(card => !card.ai_review.reviewed_at)
    };
    const shown = queue === 'ai' ? selectedByAI : filtered;
    const count = pending[queue].length;
    const discussedCard = cards.find(card => card.id === discussion?.id) ?? discussion;
    const editChain = chain => openForm('flashcard_chain', chain?.id ?? '', {
        chain,
        candidates: chain ? [...chain.cards, ...independent] : independent,
        refreshCards
    });
    let empty = 'Les cartes créées par le Master et les assistants apparaîtront ici.';
    if (queue === 'ai') {
        empty = selectedByAI.length ? 'La sélection IA du jour est terminée.' : 'Aucune carte sélectionnée par l’IA aujourd’hui.';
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
                tabIndex={queue === id ? 0 : -1} ref={queue === id ? activeTab : null} onClick={() => setQueue(id)}>
                {label}<span aria-hidden="true">{pending[id].length}</span>
            </button>)}
        </div>
        {error && <Pending error={error} />}
        {Object.keys(queues).map(id => <div key={id} id={'revision-view-' + id} role="tabpanel"
            aria-labelledby={'revision-tab-' + id} hidden={id !== queue} className={id === queue ? 'stack' : undefined}>
            {id === queue && <>
                {queue === 'algorithm' && cards.length > 0 && <div className="revision-filters">
                    <RevisionFilter label="Projets" resetLabel="Tous les projets" options={projects}
                        selected={selectedProjects} onChange={setProjectIds} />
                    <RevisionFilter label="Tags" resetLabel="Tous les tags" options={tags.map(tag => [tag, tag])}
                        selected={selectedTags} onChange={setTagIds} />
                </div>}
                <div className="panel revision-start">
                    {count ? <>
                        <p>{count} {pending[queue].some(unit => unit.card_ids)
                            ? count === 1 ? 'révision à faire' : 'révisions à faire'
                            : count === 1 ? 'carte à réviser' : 'cartes à réviser'}</p>
                        <button type="button" ref={startButton} onClick={() => {
                            setDiscussion(null);
                            setSession(true);
                        }}>Réviser</button>
                    </> : <Empty>{empty}</Empty>}
                </div>
                {discussedCard && <div className="panel revision-history">
                    <FlashcardDiscussion key={discussedCard.id} card={discussedCard}
                        state={state} drafts={drafts} requests={commentRequests.current}
                        onClose={closeDiscussion} refreshCards={refreshCards} />
                </div>}
                {(shown.length > 0 || independent.length >= 2) && <RevisionResults units={shown} state={state}
                    showReason={queue === 'ai'} openDiscussion={openDiscussion} edit={edit} discussion={discussion}
                    editChain={editChain} canCreateChain={independent.length >= 2} />}
                {data.archived_discussions?.length > 0 && <Panel title="Discussions des cartes supprimées">
                    {data.archived_discussions.map(card => <div className="row revision-archived" key={card.id}>
                        <span className="revision-preview"><MarkdownLabel text={card.question} /></span>
                        <button type="button" className="secondary" aria-expanded={discussion?.id === card.id}
                            onClick={event => openDiscussion(card, event.currentTarget)}>Ouvrir la discussion</button>
                    </div>)}
                </Panel>}
            </>}
        </div>)}
        {session && <ReviewSession queue={queue} label={queues[queue]} units={pending[queue]} state={state}
            onClose={closeSession} onReviewed={recordReview} refreshCards={refreshCards}
            drafts={drafts} requests={commentRequests.current} />}
    </div>;
}

function RevisionFilter({ label, resetLabel, options, selected, onChange }) {
    const description = selected.length === 1 ? options.find(([id]) => id === selected[0])[1]
        : selected.length ? `${selected.length} sélectionnés` : 'Sans filtre';

    return <details className="revision-filter">
        <summary><strong>{label}</strong> <span className="muted">{description}</span></summary>
        <div className="revision-filter-options" role="group" aria-label={label}>
            <div className="revision-filter-list">
                {options.map(([id, title]) => <label key={id}>
                    <input type="checkbox" checked={selected.includes(id)} onChange={event => {
                        onChange(event.target.checked ? [...selected, id] : selected.filter(item => item !== id));
                    }} />
                    <span>{title}</span>
                </label>)}
            </div>
            <button type="button" className="secondary" disabled={!selected.length} onClick={() => onChange([])}>
                {resetLabel}
            </button>
        </div>
    </details>;
}

function RevisionResults({ units, showReason, editChain, canCreateChain, ...cardProps }) {
    return <Panel title="Cartes et résultats" side={canCreateChain && <button type="button" className="secondary"
        onClick={() => editChain()}>Créer une chaîne</button>}>
        {units.map(unit => unit.card_ids
            ? <ChainResult key={unit.id} chain={unit} showReason={showReason} editChain={editChain} {...cardProps} />
            : <RevisionResult key={unit.id} card={unit.cards[0]} showReason={showReason} {...cardProps} />)}
    </Panel>;
}

function ChainResult({ chain, showReason, editChain, ...cardProps }) {
    return <details className="revision-result">
        <summary>Chaîne de {chain.cards.length} cartes · <span className="revision-preview">
            <MarkdownLabel text={chain.cards[0].question} />
        </span></summary>
        <div className="revision-details">
            <ReviewResults item={chain} state={cardProps.state} showReason={showReason} />
            <ol className="revision-chain-members">
                {chain.cards.map(card => <li key={card.id}><RevisionResult card={card} chained {...cardProps} /></li>)}
            </ol>
            <button type="button" className="secondary" onClick={() => editChain(chain)}>Modifier la chaîne</button>
        </div>
    </details>;
}

function RevisionResult({ card, state, showReason, openDiscussion, edit, discussion, chained }) {
    const [expanded, setExpanded] = useState(false);
    return <details className="revision-result" onToggle={event => setExpanded(event.currentTarget.open)}>
        <summary><span className="revision-preview"><MarkdownLabel text={card.question} /></span></summary>
        {expanded && <div className="revision-details">
            <MessageMarkdown text={card.question} />
            <div className="revision-answer">
                <h3>Réponse</h3>
                <MessageMarkdown text={card.answer} />
            </div>
            <CardLabels card={card} state={state} showRecall={!chained} />
            {!chained && <ReviewResults item={card} state={state} showReason={showReason} />}
            <div className="revision-card-actions">
                <button type="button" className="secondary" aria-expanded={discussion?.id === card.id}
                    onClick={event => openDiscussion(card, event.currentTarget)}>Commenter</button>
                <button type="button" className="secondary" onClick={() => edit(card)}>Modifier</button>
            </div>
        </div>}
    </details>;
}

function ReviewResults({ item, state, showReason }) {
    return <>
        {showReason && <ReviewReason card={item} state={state} />}
        <dl className="revision-ratings">
            {Object.entries(ratings).map(([rating, label]) => <div key={rating}>
                <dt>{label}</dt>
                <dd>{item.ratings[rating]}</dd>
            </div>)}
        </dl>
        <p className="muted">{item.last_rating
            ? `Dernière note « ${ratings[item.last_rating]} » le ${formatDate(state, item.last_reviewed_at)}`
            : 'Jamais révisée'}</p>
        {item.difficulty !== null && <p className="muted">
            Difficulté estimée {item.difficulty.toLocaleString('fr-FR', { maximumFractionDigits: 1 })}/10
        </p>}
        <p className="muted">Prochaine révision algorithmique {item.due ? 'disponible' : `le ${formatDate(state, item.due_at)}`}</p>
        {showReason && item.ai_review.reviewed_at && <p className="muted">Sélection IA révisée aujourd’hui</p>}
    </>;
}

function CardLabels({ card, state, showRecall }) {
    return <div className="revision-labels">
        <span className="muted">{state.projects[card.project]?.title || 'Sans projet'}</span>
        <span className="muted">{state.agents[card.agent]?.name
            ? 'Attribuée à ' + state.agents[card.agent].name
            : card.agent ? 'Assistant indisponible' : 'Attribution inconnue'}</span>
        {card.tags.map(tag => <Chip key={tag}>{tag}</Chip>)}
        {showRecall && card.recall_probability !== null && <Chip>Rappel estimé {displayPercent.format(card.recall_probability)}</Chip>}
    </div>;
}

function ReviewReason({ card, state }) {
    const selection = card.ai_review;
    const author = state.agents[selection.agent]?.name || 'Assistant';
    return <p className="revision-reason"><strong>{author}</strong> · {selection.reason}</p>;
}
