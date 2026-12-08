import { Slots } from '../components/Slots';
import { Panel } from '../components/ui';

export function Agenda({ state, openForm }) {
    return <Panel title="Les deux prochaines semaines"><Slots slots={state.agenda} openForm={openForm} /></Panel>;
}
