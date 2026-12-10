import { useMemo, useRef, useState } from 'react';
import FullCalendar from '@fullcalendar/react';
import interactionPlugin from '@fullcalendar/react/interaction';
import fr from '@fullcalendar/react/locales/fr';
import classicTheme from '@fullcalendar/react/themes/classic';
import timeGridPlugin from '@fullcalendar/react/timegrid';
import { useResource } from '../../hooks/useResource';
import { localMinute } from './slotTime';
import '@fullcalendar/react/skeleton.css';
import '@fullcalendar/react/themes/classic/theme.css';
import '@fullcalendar/react/themes/classic/palette.css';
import '../../styles/agenda.css';

const plugins = [classicTheme, timeGridPlugin, interactionPlugin];
const clockFormat = { hour: '2-digit', minute: '2-digit', hour12: false };
const dayFormat = { weekday: 'short', day: 'numeric' };
const weekFormat = { day: 'numeric', month: 'long', year: 'numeric' };

function contrastColor(color) {
    const [red, green, blue] = color.slice(1).match(/../g).map(channel => {
        const value = Number.parseInt(channel, 16) / 255;
        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });
    const luminance = 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    return luminance > 0.179 ? '#000000' : '#ffffff';
}

export function WeekCalendar({ timezone, revision, openForm }) {
    const calendar = useRef(null);
    const [week, setWeek] = useState(null);
    const { data: slots, error } = useResource(week ? '/api/agenda?start=' + week.start : null, { revision });
    const events = useMemo(() => (slots ?? []).map(slot => ({
        id: slot.id + '|' + slot.original,
        title: slot.title,
        start: slot.start_at ?? slot.start,
        end: slot.end ?? undefined,
        color: slot.color,
        contrastColor: contrastColor(slot.color),
        extendedProps: { slot }
    })), [slots]);

    function showWeek({ startStr, view }) {
        const start = startStr.slice(0, 10);
        setWeek(previous => previous?.start === start && previous.title === view.title
            ? previous : { start, title: view.title });
    }

    return <section className="panel agenda-panel" aria-labelledby="agenda-week">
        <div className="agenda-toolbar">
            <h2 id="agenda-week" aria-live="polite">{week?.title || 'Semaine en cours'}</h2>
            <div className="agenda-navigation" role="group" aria-label="Navigation dans l’agenda">
                <button type="button" className="secondary agenda-arrow" aria-label="Semaine précédente"
                    onClick={() => calendar.current.getApi().prev()}>‹</button>
                <button type="button" className="secondary agenda-arrow" aria-label="Semaine suivante"
                    onClick={() => calendar.current.getApi().next()}>›</button>
                <button type="button" className="secondary"
                    onClick={() => calendar.current.getApi().today()}>Aujourd’hui</button>
            </div>
        </div>
        {error && <p className="warn agenda-error" role="alert">{error}</p>}
        <div className="agenda-scroll" role="region" aria-label="Calendrier hebdomadaire" aria-busy={!slots && !error} tabIndex={0}>
            <div className="agenda-calendar">
                <FullCalendar ref={calendar} plugins={plugins} initialView="timeGridWeek" locale={fr} firstDay={1}
                    timeZone={timezone} headerToolbar={false} titleFormat={weekFormat} height="100%" allDaySlot={false} nowIndicator
                    slotDuration="00:30:00" slotHeaderInterval="01:00:00" slotHeaderFormat={clockFormat}
                    dayHeaderFormat={dayFormat} scrollTime="08:00:00"
                    eventTimeFormat={clockFormat} displayEventEnd slotEventOverlap={false}
                    defaultTimedEventDuration="00:01:00" eventMinHeight={14} eventInteractive
                    events={events} datesSet={showWeek}
                    dateClick={({ dateStr }) => {
                        const start = dateStr.slice(0, 16);
                        if (start >= localMinute(timezone)) openForm('slot', '', { start });
                    }}
                    eventClick={({ event }) => openForm('edit-slot', event.id, { slot: event.extendedProps.slot })} />
            </div>
        </div>
    </section>;
}
