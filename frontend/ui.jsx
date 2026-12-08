export const fmt = new Intl.NumberFormat('fr-FR');
const currency = new Intl.NumberFormat('fr-FR', {
    style: 'currency',
    currency: 'USD',
    maximumFractionDigits: 6
});

export const usd = microdollars => currency.format(microdollars / 1000000);
export const agentName = (state, id) => state.agents[id]?.name || id;
export const modelName = (state, id) => state.models[id]?.name || id;
export const date = (state, value, options = {}) =>
    new Intl.DateTimeFormat('fr-FR', { timeZone: state.timezone, ...options }).format(new Date(value));

export const statuses = {
    acquis: 'Acquis',
    a_revoir: 'À revoir',
    bloque: 'Bloqué',
    en_cours: 'En cours'
};

export function Panel({ title, side, children }) {
    return <section className="panel">
        <div className="panelhead"><h2>{title}</h2>{side}</div>
        {children}
    </section>;
}

export function Empty({ children }) {
    return <p className="empty">{children}</p>;
}

export function Pending({ error, children = 'Chargement…' }) {
    return error ? <p className="warn" role="alert">{error}</p> : <p>{children}</p>;
}

export function Link({ to, children }) {
    return <a href={'#' + to}>{children}</a>;
}

export function Chip({ children }) {
    return <span className="chip">{children}</span>;
}

export function Row({ title, description, side }) {
    return <div className="row">
        <div><strong>{title}</strong>{description && <small>{description}</small>}</div>
        {side}
    </div>;
}

export function CardLink({ to, title, summary }) {
    return <a className="cardlink" href={'#' + to}>
        <div><strong>{title}</strong><small>{summary}</small></div>
        <span aria-hidden="true">↗</span>
    </a>;
}

export function SelectField({ name, label, options, ...props }) {
    return <label>{label}<select name={name} {...props}>
        {Object.entries(options).map(([id, title]) => <option key={id} value={id}>{title}</option>)}
    </select></label>;
}

export function Budget({ state }) {
    const { budget, settings } = state;
    return <>
        <div className="money">{usd(budget.cost)}</div>
        <p className="muted mini">sur {usd(budget.cap)} · {settings.period === 'day' ? 'aujourd’hui' : 'ce mois'}</p>
        <progress className="progress" max={budget.cap || 1} value={Math.min(budget.cap, budget.cost + budget.held)} />
        <small>{usd(budget.available)} disponibles{budget.held > 0 && ' · ' + usd(budget.held) + ' réservés'}</small>
    </>;
}
