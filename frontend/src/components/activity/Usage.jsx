import { useResource } from '../../hooks/useResource';
import { agentName, fmt, usd } from '../../utils/format';
import { Empty, Panel, Pending } from '../ui';
import { UsagePeriodSelect } from '../UsagePeriodSelect';

const usageHeaders = ['Agent', 'Modèle', 'Appels', 'Entrée', 'Sortie', 'Coût estimé'];

export function Usage({ state, period, setPeriod, revision }) {
    const { data, error } = useResource(period === 'budget' ? null : '/api/usage?period=' + period, { revision });
    const totals = period === 'budget' ? state.budget.by_agent_model : data;
    return <Panel title="Consommation par agent" side={<UsagePeriodSelect period={period} setPeriod={setPeriod} />}>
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
