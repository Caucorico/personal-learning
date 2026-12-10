import { WeekCalendar } from '../components/agenda/WeekCalendar';

export function Agenda({ state, openForm }) {
    return <WeekCalendar timezone={state.timezone} revision={state.eventCount} openForm={openForm} />;
}
