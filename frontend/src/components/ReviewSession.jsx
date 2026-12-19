import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { action } from '../api/client';
import { FlashcardDiscussion } from './FlashcardDiscussion';
import { MessageMarkdown } from './chat/MessageMarkdown';
import { Pending } from './ui';

export const ratings = { echec: 'Échec', difficile: 'Difficile', bien: 'Bien', facile: 'Facile' };

export function ReviewSession({ queue, label, units, state, onClose, onReviewed, refreshCards, drafts, requests }) {
    const [sessionIds] = useState(() => units.map(unit => unit.id));
    const [hasChains] = useState(() => units.some(unit => unit.card_ids));
    const [reviewed, setReviewed] = useState(() => new Set());
    const [attempt, setAttempt] = useState(null);
    const [note, setNote] = useState('');
    const [grading, setGrading] = useState(false);
    const [error, setError] = useState('');
    const [discussionCard, setDiscussionCard] = useState(null);
    const dialog = useRef(null);
    const conclusion = useRef(null);
    const question = useRef(null);
    const commentButton = useRef(null);

    const available = new Map(units.map(unit => [unit.id, unit]));
    const remaining = sessionIds.filter(id => available.has(id) && !reviewed.has(id));
    const unit = available.get(discussionCard?.unitId ?? remaining[0]);
    const signature = unit && JSON.stringify([unit.id, unit.review_count, unit.card_version,
        unit.cards.map(card => [card.id, card.card_version])]);
    const steps = attempt && attempt.signature === signature ? attempt.steps : [];
    const step = unit?.cards[steps.length];
    const card = !discussionCard || step?.id === discussionCard.card.id ? step : null;
    const cardId = card?.id;
    const finished = remaining.length === 0 && !discussionCard;

    useLayoutEffect(() => {
        dialog.current.showModal();
    }, []);

    useEffect(() => {
        if (finished) conclusion.current?.focus();
    }, [finished]);

    useEffect(() => {
        if (cardId) question.current?.focus();
    }, [cardId]);

    useEffect(() => {
        if (attempt && attempt.signature !== signature) {
            setAttempt(null);
            setNote('La chaîne a changé pendant la session. Les notes en cours ont été réinitialisées.');
        }
    }, [attempt, signature]);

    function closeDiscussion() {
        setDiscussionCard(null);
        commentButton.current?.focus();
    }

    async function grade(card, rating) {
        setError('');
        setNote('');
        const args = { id: unit.id, queue, review_count: unit.review_count, card_version: unit.card_version };
        if (unit.card_ids) {
            const graded = [...steps, { id: card.id, rating, card_version: card.card_version }];
            if (graded.length < unit.cards.length) {
                setAttempt({ signature, steps: graded });
                setDiscussionCard(null);
                return;
            }
            args.steps = graded;
        } else {
            args.rating = rating;
        }

        setGrading(true);
        try {
            const result = await action('review_flashcard', args);
            onReviewed(result);
            setReviewed(previous => new Set(previous).add(unit.id));
            setAttempt(null);
            setDiscussionCard(null);
            if (unit.card_ids) setNote(`Chaîne évaluée « ${ratings[result.last_rating]} ».`);
        } catch (failure) {
            setError(failure.message);
        } finally {
            refreshCards();
            setGrading(false);
        }
    }

    return <dialog className="revision-session" ref={dialog} aria-labelledby="revision-session-title" onClose={onClose}
        onCancel={event => { if (grading) event.preventDefault(); }}>
        <div className="revision-session-content">
            <header className="revision-session-header">
                <h2 id="revision-session-title">{label}</h2>
                <button type="button" className="secondary" disabled={grading} onClick={() => dialog.current.close()}>
                    {finished ? 'Retour aux cartes' : 'Quitter la session'}
                </button>
            </header>
            {error && <Pending error={error} />}
            <div className={'revision-session-step' + (unit?.card_ids ? ' has-chain' : '')}>
                {unit?.card_ids && <ChainProgress count={unit.cards.length} index={steps.length} />}
                <div className="revision-card" aria-busy={grading}>
                    {finished ? <div ref={conclusion} tabIndex={-1} className="revision-conclusion">
                        <h3>Session terminée</h3>
                        <p>{reviewed.size} {hasChains
                            ? reviewed.size === 1 ? 'révision terminée' : 'révisions terminées'
                            : reviewed.size === 1 ? 'carte révisée' : 'cartes révisées'}</p>
                    </div> : <>
                        {card && <ReviewCard key={card.id + '/' + card.card_version + '/' + card.review_count}
                            card={card} grade={grade} grading={grading} question={question}
                            discussionOpen={!!discussionCard} commentButton={commentButton}
                            onComment={() => discussionCard ? closeDiscussion() : setDiscussionCard({ unitId: unit.id, card })} />}
                        {discussionCard && <FlashcardDiscussion card={card ?? discussionCard.card} attached={!!card} state={state}
                            drafts={drafts} requests={requests} onClose={closeDiscussion} refreshCards={refreshCards} />}
                    </>}
                </div>
            </div>
            {note && <p className="muted" role="status">{note}</p>}
            {!finished && <p className="revision-progress muted" role="status">
                {remaining.length} {hasChains
                    ? remaining.length === 1 ? 'révision restante' : 'révisions restantes'
                    : remaining.length === 1 ? 'carte restante' : 'cartes restantes'}
            </p>}
        </div>
    </dialog>;
}

function ChainProgress({ count, index }) {
    return <ol className="revision-chain-progress" aria-label={`Chaîne, étape ${index + 1} sur ${count}`}
        style={{ '--chain-progress': index / (count - 1) }}>
        {Array.from({ length: count }, (_, position) => <li key={position} aria-current={position === index ? 'step' : undefined}
            className={position < index ? 'completed' : undefined}>
            <span className="revision-step-number">{position + 1}</span>
        </li>)}
    </ol>;
}

function ReviewCard({ card, grade, grading, question, discussionOpen, commentButton, onComment }) {
    const [revealed, setRevealed] = useState(false);
    const answer = useRef(null);

    useEffect(() => {
        if (revealed) answer.current?.focus();
    }, [revealed]);

    return <article>
        <div className="revision-question" tabIndex={-1} ref={question}><MessageMarkdown text={card.question} /></div>
        {revealed && <>
            <div className="revision-answer" tabIndex={-1} ref={answer}>
                <h3>Réponse</h3>
                <MessageMarkdown text={card.answer} />
            </div>
            <div className="revision-grade" role="group" aria-label="Évaluer le rappel">
                {Object.entries(ratings).map(([rating, label]) =>
                    <button className={rating === 'echec' ? 'secondary danger' : rating === 'difficile' ? 'secondary' : undefined}
                        key={rating} type="button" disabled={grading} onClick={() => grade(card, rating)}>{label}</button>)}
            </div>
        </>}
        <div className="revision-card-actions">
            {!revealed && <button type="button" onClick={() => setRevealed(true)}>Afficher la réponse</button>}
            <button type="button" className="secondary" ref={commentButton} aria-expanded={discussionOpen}
                onClick={onComment} disabled={grading}>Commenter</button>
        </div>
    </article>;
}
