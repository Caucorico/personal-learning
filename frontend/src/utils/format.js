export const fmt = new Intl.NumberFormat('fr-FR');
const currency = new Intl.NumberFormat('fr-FR', {
    style: 'currency',
    currency: 'USD',
    maximumFractionDigits: 6
});

export const usd = microdollars => currency.format(microdollars / 1000000);
export const agentName = (state, id) => state.agents[id]?.name || state.mission_agents?.[id] || id;
export const modelName = (state, id) => state.models[id]
    ? [state.models[id].name, state.models[id].connection_name].filter(Boolean).join(' · ')
    : id;
export const date = (state, value, options = {}) =>
    new Intl.DateTimeFormat('fr-FR', { timeZone: state.timezone, ...options }).format(new Date(value));

export const statuses = {
    acquis: 'Acquis',
    a_revoir: 'À revoir',
    bloque: 'Bloqué',
    en_cours: 'En cours'
};

export const taskStatuses = { todo: 'À faire', done: 'Terminée' };
