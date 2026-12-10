const periods = { budget: 'Période du budget', today: 'Aujourd’hui', month: 'Ce mois', previous: 'Mois précédent', all: 'Depuis le début' };

export function UsagePeriodSelect({ period, setPeriod }) {
    return <select id="usage-period" aria-label="Période de consommation" value={period} onChange={event => setPeriod(event.target.value)}>
        {Object.entries(periods).map(([id, title]) => <option key={id} value={id}>{title}</option>)}
    </select>;
}
