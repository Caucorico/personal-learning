import { Temporal } from 'temporal-polyfill';

export function localMinute(timezone) {
    return Temporal.Now.zonedDateTimeISO(timezone).add({ minutes: 1 }).toPlainDateTime().toString({ smallestUnit: 'minute' });
}

export function slotTimeLabel(start) {
    return Temporal.PlainDateTime.from(start).toLocaleString('fr-FR', { dateStyle: 'long', timeStyle: 'short' });
}
