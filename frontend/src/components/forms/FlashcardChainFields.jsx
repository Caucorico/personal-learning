import { useState } from 'react';
import { MarkdownLabel } from '../chat/MessageMarkdown';

export function FlashcardChainFields({ cards, initialIds }) {
    const [ids, setIds] = useState(initialIds);
    const byId = new Map(cards.map(card => [card.id, card]));

    function move(index, offset) {
        setIds(previous => {
            const ordered = [...previous];
            const destination = index + offset;
            [ordered[index], ordered[destination]] = [ordered[destination], ordered[index]];
            return ordered;
        });
    }

    return <>
        <label>Ajouter une carte
            <select value="" onChange={event => {
                const id = event.target.value;
                if (id) setIds(previous => [...previous, id]);
            }}>
                <option value="">Choisir une carte</option>
                {cards.filter(card => !ids.includes(card.id)).map(card =>
                    <option key={card.id} value={card.id}>{card.question.trimStart().split(/\r?\n/, 1)[0].slice(0, 100)}</option>)}
            </select>
        </label>
        <input type="hidden" name="card_ids" value={JSON.stringify(ids)} />
        {ids.length > 0 && <ol className="revision-chain-edit" aria-label="Ordre de révision">
            {ids.map((id, index) => <li key={id}>
                <span><MarkdownLabel text={byId.get(id).question} /></span>
                <div className="revision-chain-order">
                    <button className="secondary" type="button" disabled={index === 0}
                        aria-label={`Monter la carte ${index + 1}`} onClick={() => move(index, -1)}>↑</button>
                    <button className="secondary" type="button" disabled={index === ids.length - 1}
                        aria-label={`Descendre la carte ${index + 1}`} onClick={() => move(index, 1)}>↓</button>
                    <button className="secondary" type="button" aria-label={`Retirer la carte ${index + 1}`}
                        onClick={() => setIds(previous => previous.filter(item => item !== id))}>×</button>
                </div>
            </li>)}
        </ol>}
        <p className="muted">Choisis au moins deux cartes dans leur ordre de révision.</p>
    </>;
}
