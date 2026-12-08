import { usd } from '../utils/format';

export function Budget({ state }) {
    const { budget, settings } = state;
    return <>
        <div className="money">{usd(budget.cost)}</div>
        <p className="muted mini">sur {usd(budget.cap)} · {settings.period === 'day' ? 'aujourd’hui' : 'ce mois'}</p>
        <progress className="progress" max={budget.cap || 1} value={Math.min(budget.cap, budget.cost + budget.held)} />
        <small>{usd(budget.available)} disponibles{budget.held > 0 && ' · ' + usd(budget.held) + ' réservés'}</small>
    </>;
}
