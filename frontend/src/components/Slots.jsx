import { Empty, Row } from './ui';

const repeats = { once: 'Ponctuel', daily: 'Chaque jour', weekly: 'Chaque semaine' };

export function Slots({ slots, openForm }) {
    if (!slots.length) return <Empty>Aucun créneau prévu sur les quatorze prochains jours.</Empty>;
    return slots.map(slot => {
        const key = slot.id + '|' + slot.original;
        const start = slot.start.replace('T', ' · ').replace(/^(\d{4})-(\d{2})-(\d{2})/, '$3/$2/$1');
        return <Row key={key} title={slot.title} description={start + ' · ' + repeats[slot.repeat]}
            side={openForm && <button type="button" className="secondary" onClick={() => openForm('postpone', key)}>Reporter</button>} />;
    });
}
