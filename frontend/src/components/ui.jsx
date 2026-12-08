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
