import { useResource } from '../../hooks/useResource';
import { agentName, fmt, usd } from '../../utils/format';
import { Empty, Panel, Pending } from '../ui';

const periods = { budget: 'Période du budget', today: 'Aujourd’hui', month: 'Ce mois', previous: 'Mois précédent', all: 'Depuis le début' };
const usageHeaders = ['Agent', 'Modèle', 'Appels', 'Entrée', 'Sortie', 'Coût estimé'];

export function Usage({ state, period, setPeriod, revision }) {
    const { data, error } = useResource(period === 'budget' ? null : '/api/usage?period=' + period, { revision });
    const totals = period === 'budget' ? state.budget.by_agent_model : data;
    const picker = <select id="usage-period" aria-label="Période de consommation" value={period} onChange={event => setPeriod(event.target.value)}>
        {Object.entries(periods).map(([id, title]) => <option key={id} value={id}>{title}</option>)}
    </select>;
    return <Panel title="Consommation par agent" side={picker}>
        {(error || !totals) && <Pending error={error} />}
        {totals && (totals.length ? <div className="tablewrap"><table>
            <thead><tr>{usageHeaders.map(label => <th key={label} scope="col">{label}</th>)}</tr></thead>
            <tbody>{totals.map(row => {
                const suffix = row.unknown_tokens ? ' + inconnu' : '';
                return <tr key={row.agent + '|' + row.model}>
                    <td>{agentName(state, row.agent)}</td><td>{row.model}</td><td>{fmt.format(row.calls)}</td>
                    <td>{fmt.format(row.input) + suffix}</td><td>{fmt.format(row.output) + suffix}</td><td>{usd(row.cost)}</td>
                </tr>;
            })}</tbody>
        </table></div> : <Empty>Aucun appel comptabilisé.</Empty>)}
    </Panel>;
}
