(function atelier() {
    'use strict';
    const $ = sel => document.querySelector(sel);
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        '\'': '&#39;'
    }[c]));
    const pages = {
        today: 'Aujourd’hui',
        rooms: 'Salons',
        telegram: 'Telegram',
        projects: 'Projets',
        agenda: 'Agenda',
        agents: 'Assistants',
        activity: 'Activité',
        settings: 'Réglages'
    };
    const fmt = new Intl.NumberFormat('fr-FR');
    const usd = n => new Intl.NumberFormat('fr-FR', {
        style: 'currency',
        currency: 'USD',
        maximumFractionDigits: 6
    }).format(n / 1000000);
    const date = (s, opts = {}) => new Intl.DateTimeFormat('fr-FR', {
        timeZone: state.timezone,
        ...opts
    }).format(new Date(s));
    const localDate = s => s.replace('T', ' · ').replace(/^(\d{4})-(\d{2})-(\d{2})/, '$3/$2/$1');
    const route = () => (location.hash.slice(1).split('?')[0] || 'today').split('/');
    const panel = (title, body, link = '') => `<section class="panel"><div class="panelhead"><h2>${ esc(title) }</h2>${ link }</div>${ body }</section>`;
    const empty = text => `<p class="empty">${ esc(text) }</p>`;
    const anchor = (to, text) => `<a href="#${ esc(to) }">${ esc(text) }</a>`;
    const btn = (action, label, id = '', secondary = false) => `<button type="button" ${ secondary ? 'class="secondary"' : '' } data-action="${ esc(action) }" data-id="${ esc(id) }">${ esc(label) }</button>`;
    const chip = text => `<span class="chip">${ esc(text) }</span>`;
    const row = (title, body = '', side = '') => `<div class="row"><div><strong>${ esc(title) }</strong>${ body ? `<small>${ esc(body) }</small>` : '' }</div>${ side }</div>`;
    const actLink = (to, title, summary) => `<a class="cardlink" href="#${ esc(to) }"><div><strong>${ esc(title) }</strong><small>${ esc(summary) }</small></div><span aria-hidden="true">↗</span></a>`;
    const options = (values, current) => Object.entries(values).map(([v, label]) => `<option value="${ esc(v) }"${ v === current ? ' selected' : '' }>${ esc(label) }</option>`).join('');
    const field = (name, label, value = '', type = 'text', required = true) => `<label>${ esc(label) }${ type === 'textarea' ? `<textarea rows="4" name="${ esc(name) }" ${ required ? 'required' : '' }>${ esc(value) }</textarea>` : `<input name="${ esc(name) }" type="${ type }" value="${ esc(value) }" ${ required ? 'required' : '' }>` }</label>`;
    const select = (name, label, values, current) => `<label>${ esc(label) }<select name="${ esc(name) }">${ options(values, current) }</select></label>`;
    const table = (headers, rows) => `<div class="tablewrap"><table><thead><tr>${ headers.map(v => `<th>${ esc(v) }</th>`).join('') }</tr></thead><tbody>${ rows.map(cols => `<tr>${ cols.map(v => `<td>${ esc(v) }</td>`).join('') }</tr>`).join('') }</tbody></table></div>`;
    const drafts = new Map();
    const pendingMessages = new Map();
    const cache = new Map();
    let state, signature = '', formSubmit, notificationTimer, busy = false, loading = false, requestedRefresh = false;
    const agentName = id => state.agents[id]?.name || id;
    const modelName = id => state.models[id]?.name || id;
    function notify(text) {
        $('#notice').textContent = text;
        clearTimeout(notificationTimer);
        notificationTimer = setTimeout(() => $('#notice').textContent = '', 5500);
    }
    async function request(url, opts) {
        const res = await fetch(url, opts);
        const data = await res.json();
        if (!res.ok)
            throw new Error(data.error || `Erreur HTTP ${ res.status }`);
        return data;
    }
    async function action(name, args = {}) {
        const data = await request('/api/action', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': $('meta[name=csrf]').content
            },
            body: JSON.stringify({
                action: name,
                args
            })
        });
        return data.result;
    }
    function modal(title, html, fn) {
        $('#form-title').textContent = title;
        $('#fields').innerHTML = html;
        $('#form .form-error').textContent = '';
        formSubmit = fn;
        $('#dialog').showModal();
        $('#fields input,#fields select,#fields textarea')?.focus();
    }
    function modelFields(current) {
        const cfg = state.models[current] || state.models.local;
        const providers = Object.fromEntries(Object.values(state.models).map(m => [
            m.provider,
            m.provider === 'local' ? 'Local' : m.provider
        ]));
        return select('provider', 'Fournisseur', providers, cfg.provider) + select('model', 'Modèle', modelOptions(cfg.provider), current);
    }
    function modelOptions(provider) {
        return Object.fromEntries(Object.entries(state.models).filter(([, m]) => m.provider === provider).map(([id, m]) => [
            id,
            m.name
        ]));
    }
    function composer(room, where) {
        const key = where + room;
        return `<form class="composer" data-room="${ esc(room) }" data-draft="${ esc(key) }"><textarea aria-label="Message" name="text" placeholder="Écris ton message…" maxlength="16000" required>${ esc(drafts.get(key) || '') }</textarea><button type="submit">Envoyer <span aria-hidden="true">↗</span></button></form>`;
    }
    function spend() {
        const b = state.budget;
        return `<div class="money">${ usd(b.cost) }</div><p class="muted mini">sur ${ usd(b.cap) } · ${ state.settings.period === 'day' ? 'aujourd’hui' : 'ce mois' }</p><progress class="progress" max="${ b.cap || 1 }" value="${ Math.min(b.cap, b.cost + b.held) }"></progress><small>${ usd(b.available) } disponibles${ b.held ? ' · ' + usd(b.held) + ' réservés' : '' }</small>`;
    }
    function slots(list, change = false) {
        return list.length ? list.map(s => row(s.title, `${ localDate(s.start) } · ${ {
            once: 'Ponctuel',
            daily: 'Chaque jour',
            weekly: 'Chaque semaine'
        }[s.repeat] }`, change ? btn('postpone', 'Reporter', s.id + '|' + s.original, true) : '')).join('') : empty('Aucun créneau prévu sur les quatorze prochains jours.');
    }
    function events(list) {
        return list.length ? list.map(e => row(e.text, agentName(e.agent) + ' · ' + e.kind, `<small class="${ e.kind === 'erreur' ? 'warn' : 'time' }">${ esc(date(e.at, {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit'
        })) }</small>`)).join('') : empty('Les réveils et les actions des assistants apparaîtront ici.');
    }
    function home() {
        const compose = `<section class="panel compose"><div class="meta"><span class="avatar">M</span><strong>${ esc(agentName('master')) }</strong>${ chip(modelName(state.agents.master.model)) }</div><h2>Parler au Master</h2>${ composer('general', 'home') }</section>`;
        return `<div class="grid"><div class="stack">${ compose }${ panel('Projets en cours', Object.entries(state.projects).slice(0, 4).map(([id, p]) => actLink('projects/' + id, p.title, p.goal)).join(''), anchor('projects', 'Voir tout')) }${ panel('Derniers événements', events(state.events.slice(0, 4)), anchor('activity', 'Journal')) }</div><div class="stack">${ panel('Agenda', slots(state.agenda.slice(0, 3)), anchor('agenda', 'Ouvrir')) }${ panel('Budget IA', spend(), anchor('settings', 'Régler')) }</div></div>`;
    }
    function bubble(message, details = '') {
        const author = message.author === 'user' ? 'Moi' : agentName(message.author);
        const when = date(message.at, {dateStyle: 'short', timeStyle: 'short'});
        return `<article class="bubble ${ message.author === 'user' ? 'mine' : '' }"><small>${ esc([author, when, details].filter(Boolean).join(' · ')) }</small><p>${ esc(message.text) }</p></article>`;
    }
    async function telegram() {
        const messages = await request('/api/telegram');
        const labels = {queued: 'En attente', sending: 'En cours d’envoi', sent: 'Accepté par Telegram', failed: 'Refusé', unknown: 'Envoi non confirmé'};
        const history = messages.map(m => bubble(m, m.delivery.map(s => labels[s] || s).join(' / '))).join('');
        return panel('Conversation privée', `<div class="flow">${ history || empty('Aucun échange avec le Master sur Telegram.') }</div>`, chip('Lecture seule'));
    }
    function rooms(id) {
        const r = state.rooms[id] || state.rooms.general;
        if (!state.rooms[id])
            id = 'general';
        const list = Object.entries(state.rooms).map(([k, v]) => `<a class="${ k === id ? 'active' : '' }" href="#rooms/${ esc(k) }">${ esc(v.name) }</a>`).join('');
        const messages = state.messages.filter(m => m.room === id);
        const bubbles = messages.map(m => bubble(m)).join('');
        return `<div class="grid rooms">${ panel('Salons', `<div class="roomlist">${ list }</div>`) }${ panel(r.name, `<div class="flow">${ bubbles || empty('Commence la conversation dans ce salon.') }</div>${ composer(id, 'room') }`, chip(agentName(r.agent))) }</div>`;
    }
    async function program(key) {
        if (!cache.has(key)) {
            cache.set(key, request('/api/program' + (key === 'modules' ? '' : '?lesson=' + encodeURIComponent(key))).catch(e => {
                cache.delete(key);
                throw e;
            }));
        }
        return cache.get(key);
    }
    async function projects(id, lesson) {
        const p = state.projects[id];
        if (!p)
            return `<div class="cards">${ Object.entries(state.projects).map(([k, v]) => `<section class="panel"><div><h2>${ esc(v.title) }</h2><p class="muted spaced">${ esc(v.goal) }</p></div>${ anchor('projects/' + k, 'Ouvrir le projet →') }</section>`).join('') }</div>`;
        const sessions = state.sessions.filter(s => s.project === id).reverse();
        const progress = state.progress[id] || { sessions: 0, lessons: {} };
        const statusName = value => ({acquis:'Acquis',a_revoir:'À revoir',bloque:'Bloqué',en_cours:'En cours'})[value] || value;
        const lessonLabel = key => [key, statusName(progress.lessons[key])].filter(Boolean).join(' · ');
        const acquired = Object.values(progress.lessons).filter(status => status === 'acquis').length;
        const actions = btn('project', 'Modifier', id, true) + ' ' + btn('session', 'Consigner une séance', id);
        if (lesson) {
            const detail = p.lessons?.[lesson] || (p.curriculum ? await program(lesson) : null);
            if (!detail)
                return empty('Leçon inconnue.');
            const d = detail.source;
            const body = d ? `<p>${ esc(d.activite) }</p>${ row('Prérequis', d.prerequis.join(' · ')) }${ row('Critères de réussite', d.criteres_reussite.join(' · ')) }<details><summary>Consignes du tuteur</summary><p class="prose">${ esc(d.prompt_agent) }</p></details>` : `<p class="prose">${ esc(detail.content) }</p>`;
            return `<div class="stack">${ anchor('projects/' + id, '← ' + p.title) }${ panel(d?.titre || detail.title, body, chip(lessonLabel(lesson))) }${ btn('session', 'Consigner une séance', id + '|' + lesson) }</div>`;
        }
        let modules = '';
        if (p.curriculum) {
            const groups = await program('modules');
            modules = groups.map(m => `<details><summary>${ esc(m.title) } <small> · ${ m.lessons.length } leçon(s)</small></summary>${ m.lessons.map(l => actLink('projects/' + id + '/' + l.id, l.title, lessonLabel(l.id))).join('') }</details>`).join('');
        }
        const documents = Object.entries(state.documents).filter(([, w]) => w.project === id).map(([k, w]) => actLink('work/' + k, w.title, agentName(w.agent))).join('');
        const custom = Object.entries(p.lessons || {}).map(([k, l]) => actLink('projects/' + id + '/' + k, l.title, lessonLabel(k))).join('');
        return `<div class="stack">${ anchor('projects', '← Tous les projets') }${ panel(p.title, `<p class="prose">${ esc(p.goal) }</p><p class="prose">${ esc(p.notes || '') }</p><p class="muted">${ progress.sessions } séance(s) enregistrée(s) · ${ acquired } leçon(s) acquise(s)</p><div class="toolbar spaced">${ actions }</div>`) }${ panel('Séances', sessions.map(s => row(s.summary, [
            s.lesson,
            s.status,
            date(s.at)
        ].filter(Boolean).join(' · '))).join('') || empty('Aucune séance consignée.')) }${ documents ? panel('Documents de mission', documents) : '' }${ modules || custom ? panel('Parcours', custom + modules) : '' }</div>`;
    }
    function agents() {
        return `<div class="cards">${ Object.entries(state.agents).map(([id, a]) => `<section class="panel"><div class="meta"><span class="avatar">${ esc(a.name.slice(0, 1)) }</span><h2>${ esc(a.name) }</h2></div><p>${ esc(a.role) }</p><div>${ chip(modelName(a.model)) }</div><div class="toolbar">${ btn('agent', 'Configurer', id, true) }${ btn('token', 'Clé MCP', id, true) }</div></section>`).join('') }</div>`;
    }
    let usagePeriod = 'budget';
    const kindLabel = kind => ({ia: 'Appel IA', mcp: 'MCP', telegram: 'Telegram'}[kind] || kind.charAt(0).toUpperCase() + kind.slice(1));
    const triggerLabel = trigger => ({wake:'Réveil périodique', user:'Message utilisateur', mission:'Mission', submit_result:'Remise de bilan', message_agent:'Échange interne'})[trigger] || trigger;
    function eventRow(event) {
        const details = event.details || {};
        const fields = [
            ['Date', date(event.at, {dateStyle:'full', timeStyle:'long'})],
            ['Assistant', agentName(event.agent)], ['Mission', event.mission],
            ['Exécution', details.job], ['Déclencheur', triggerLabel(details.trigger)],
            ['Canal', details.channel], ['Source', details.source], ['Modèle', details.model], ['Outil', details.tool],
            ['Rôle de l’outil', details.description], ['Appel IA', details.model_call], ['Tour', details.round],
            ['Identifiant de l’appel d’outil', details.call_id], ['État', details.outcome], ['Code', details.code]
        ];
        if (details.model_call) {
            const measured = Number.isInteger(details.input_tokens) && Number.isInteger(details.output_tokens);
            fields.push(['Tokens de l’appel IA', measured
                ? `${fmt.format(details.input_tokens)} en entrée + ${fmt.format(details.output_tokens)} en sortie = ${fmt.format(details.input_tokens + details.output_tokens)} au total`
                : (details.outcome === 'En cours' ? 'En attente' : 'Consommation inconnue')]);
        }
        if (Number.isInteger(details.model_calls)) {
            fields.push(['Appels au modèle',fmt.format(details.model_calls)]);
            if (details.unmeasured_calls === 0 || details.unmeasured_calls < details.model_calls) {
                fields.push([details.unmeasured_calls ? 'Tokens mesurés (partiel)' : 'Tokens de l’exécution',
                    `${fmt.format(details.job_input)} en entrée + ${fmt.format(details.job_output)} en sortie = ${fmt.format(details.job_input + details.job_output)} au total`]);
            }
            if (details.unmeasured_calls)
                fields.push(['Appels sans compteurs',fmt.format(details.unmeasured_calls)]);
        }
        if (event.kind === 'erreur' || details.error) {
            if (details.error && details.error !== event.text)
                fields.push(['Événement', event.text]);
            fields.push(['Message d’erreur', details.error || event.text]);
        } else {
            fields.push(['Message', event.text]);
        }
        const body = fields.filter(([, value]) => value != null && value !== '').map(([key, value]) => `<dt>${esc(key)}</dt><dd>${esc(value)}</dd>`).join('');
        const missing = event.kind === 'ia' ? 'Le prompt et la réponse de cet ancien appel n’ont pas été enregistrés.' : 'Arguments et réponse non enregistrés pour cet appel.';
        const trace = event.has_trace ? '<div class="journal-trace" aria-live="polite"></div>'
            : (event.has_trace === false ? `<p class="muted mini">${missing}</p>` : '');
        const related = (details.model_call ? anchor('activity?model_call=' + encodeURIComponent(details.model_call),'Voir cet appel et ses outils') : '')
            + (details.job ? anchor('activity?job=' + encodeURIComponent(details.job),'Voir toute l’exécution') : '');
        const stamp = date(event.at, {day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit'});
        const title = event.kind === 'ia'
            ? [triggerLabel(details.trigger), details.round && 'Tour ' + details.round, modelName(details.model)].filter(Boolean).join(' · ') || event.text
            : event.text;
        return `<details class="journal-entry" data-event-id="${esc(event.id)}"><summary>
            <time datetime="${esc(event.at)}">${esc(stamp)}</time><span class="journal-kind${event.kind === 'erreur' ? ' journal-error' : ''}">${esc(kindLabel(event.kind))}</span>
            <span class="journal-title">${esc(title)}</span><span class="journal-agent">${esc(agentName(event.agent))}</span>
            </summary><dl>${body}</dl>${trace}${related}</details>`;
    }
    function readableJson(value) {
        if (typeof value === 'string') {
            try { value = JSON.parse(value); } catch { return value; }
        }
        return JSON.stringify(value,null,2);
    }

    function showModelTrace(box, trace) {
        if (!box.querySelector('[data-prompt]')) {
            box.innerHTML = '<h3>Prompt</h3><pre data-prompt></pre><details><summary>Requête complète (JSON)</summary><pre data-request></pre></details>'
                + '<h3>Réponse complète</h3><p data-error></p><pre data-response></pre><details><summary>Corps brut reçu</summary><pre data-raw></pre></details>';
        }
        const prompt = box.querySelector('[data-prompt]');
        const requestBody = box.querySelector('[data-request]');
        requestBody.parentElement.hidden = trace.request === null;
        if (trace.request === null) {
            prompt.textContent = trace.pending ? 'Préparation de la requête…' : 'Requête indisponible.';
        } else if (!requestBody.hasChildNodes()) {
            const payload = JSON.parse(trace.request);
            const messages = (payload.input ?? payload.messages).map(item =>
                typeof item.content === 'string' ? item.role + '\n' + readableJson(item.content) : readableJson(item));
            prompt.textContent = [payload.instructions ?? payload.system,...messages].join('\n\n');
            requestBody.textContent = trace.request;
        }
        const error = box.querySelector('[data-error]');
        error.hidden = !trace.error;
        error.textContent = trace.error;
        const raw = box.querySelector('[data-raw]');
        raw.textContent = trace.response;
        raw.parentElement.hidden = trace.response === null || trace.response === '';
        box.querySelector('[data-response]').textContent = trace.response === null
            ? (trace.pending ? 'En attente de la réponse…' : 'Aucune réponse enregistrée.')
            : (trace.response === '' ? 'Le fournisseur a renvoyé un corps vide.' : readableJson(trace.response));
    }

    async function loadEventTrace(entry) {
        const box = entry.querySelector('.journal-trace');
        if (!box || box.dataset.state)
            return;
        box.dataset.state = 'loading';
        if (!box.hasChildNodes())
            box.textContent = 'Chargement de l’appel…';
        try {
            const trace = await request('/api/events/' + encodeURIComponent(entry.dataset.eventId) + '/trace');
            if (trace.kind === 'ia') {
                showModelTrace(box,trace);
                if (trace.pending) {
                    setTimeout(() => {
                        delete box.dataset.state;
                        if (entry.isConnected && entry.open)
                            loadEventTrace(entry);
                    },2500);
                    return;
                }
            } else {
                box.innerHTML = '<h3>Arguments</h3><pre></pre><h3>Réponse de l’outil</h3><pre></pre>';
                const [args, result] = box.querySelectorAll('pre');
                args.textContent = JSON.stringify(trace.arguments,null,2);
                result.textContent = JSON.stringify(trace.response,null,2);
            }
            box.dataset.state = 'loaded';
        } catch (error) {
            delete box.dataset.state;
            box.textContent = error.message + ' Referme puis rouvre cet événement pour réessayer.';
        }
    }
    document.addEventListener('toggle', e => {
        if (e.target.matches('details.journal-entry[open]'))
            loadEventTrace(e.target);
    }, true);
    function eventJournal(log, query) {
        const types = Object.fromEntries(log.kinds.map(kind => [kind, kindLabel(kind)]));
        const agents = Object.fromEntries(Object.entries(state.agents).map(([id, agent]) => [id, agent.name]));
        const call = query.get('model_call');
        const job = query.get('job');
        const scope = call ? `<p>Appel IA <code>${esc(call)}</code> · Un tour du modèle et les outils demandés pendant ce tour.</p>`
            : (job ? `<p>Exécution <code>${esc(job)}</code> · Tous les tours et outils associés au même déclenchement.</p>` : '');
        const hidden = ['model_call','job'].filter(key=>query.get(key)).map(key=>`<input type="hidden" name="${key}" value="${esc(query.get(key))}">`).join('');
        const filters = scope + `<form id="event-filters">${hidden}${select('kind','Type',{'':'Tous les types',...types},query.get('kind') || '')}
            ${select('agent','Assistant',{'':'Tous les assistants',...agents},query.get('agent') || '')}
            <label>Rechercher<input type="search" name="q" maxlength="250" placeholder="Message, erreur, outil…" value="${esc(query.get('q') || '')}"></label>
            <button type="submit">Filtrer</button>${['kind','agent','q','model_call','job'].some(k=>query.get(k)) ? anchor('activity','Effacer les filtres') : ''}</form>`;
        function pageLink(page, title) {
            if (page < 1 || page > log.pages)
                return `<span aria-disabled="true">${title}</span>`;
            const params = new URLSearchParams(query);
            params.set('page',page);
            params.set('until',log.until);
            return anchor('activity?' + params.toString(),title);
        }
        const latest = new URLSearchParams(query);
        latest.delete('until');
        latest.delete('page');
        const recent = log.latest > log.until ? anchor('activity?' + latest.toString(),'Actualiser le journal') : '';
        const list = log.items.length ? log.items.map(eventRow).join('') : empty('Aucun événement pour cette sélection.');
        const pager = log.pages > 1 ? `<nav class="journal-pager" aria-label="Pagination du journal">${pageLink(log.page-1,'Précédente')}<span>Page ${log.page} sur ${log.pages}</span>${pageLink(log.page+1,'Suivante')}</nav>` : '';
        return panel('Journal des événements', filters + recent + list + pager, `<small>${fmt.format(log.total)} événement${log.total > 1 ? 's' : ''}</small>`);
    }
    async function activity() {
        const b = state.budget, c = state.context;
        const periods = {budget:'Période du budget',today:'Aujourd’hui',month:'Ce mois',previous:'Mois précédent',all:'Depuis le début'};
        const picker = '<select id="usage-period" aria-label="Période de consommation">'+options(periods,usagePeriod)+'</select>';
        const query = new URLSearchParams(location.hash.split('?')[1]);
        const [log, totals] = await Promise.all([
            request('/api/events?' + query.toString()),
            usagePeriod === 'budget' ? b.by_agent_model : request('/api/usage?period='+encodeURIComponent(usagePeriod))
        ]);
        const usage = totals.map(x => [
            agentName(x.agent),
            x.model,
            fmt.format(x.calls),
            fmt.format(x.input) + (x.unknown_tokens ? ' + inconnu' : ''),
            fmt.format(x.output) + (x.unknown_tokens ? ' + inconnu' : ''),
            usd(x.cost)
        ]);
        const held = state.holds.map(r => row(agentName(r.agent) + ' · ' + usd(r.reserved), modelName(r.model) + ' · ' + date(r.at), r.can_reconcile ? btn('reconcile', 'Rapprocher', r.id, true) : chip('En cours'))).join('');
        const context = c ? `<div class="money">≈ ${ fmt.format(c.remaining_estimate) }</div><p class="muted mini">tokens disponibles sur ${ fmt.format(c.window) }</p><progress class="progress" max="${ c.window }" value="${ Math.min(c.window, c.output_reserved + (c.input_reported ?? c.input_estimate)) }"></progress><small>${ c.input_reported === undefined ? '≈ ' + fmt.format(c.input_estimate) : fmt.format(c.input_reported) } en entrée · ${ fmt.format(c.output_reserved) } réservés en sortie<br>${ esc(modelName(c.model)) } · ${ esc(date(c.at, {
            hour: '2-digit',
            minute: '2-digit'
        })) }</small>` : empty('La première requête du Master alimentera cette estimation.');
        return `<div class="stack"><div class="grid">${ panel('Budget de la période', spend()) }${ panel('Contexte du Master', context) }</div>${eventJournal(log,query)}${ panel('Consommation par agent', usage.length ? table([
            'Agent',
            'Modèle',
            'Appels',
            'Entrée',
            'Sortie',
            'Coût estimé'
        ], usage) : empty('Aucun appel comptabilisé.'),picker) }${ held ? panel('Réservations en attente', held) : '' }</div>`;
    }
    function settings() {
        return `<div class="grid"><div class="stack">${ panel('Budget et nouveaux assistants', row('Plafond commun', usd(state.settings.cap) + ' / ' + (state.settings.period === 'day' ? 'jour' : 'mois')) + row('Modèle par défaut', modelName(state.settings.default)) + btn('settings', 'Modifier les réglages')) }${ panel('Mes préférences', Object.entries(state.profile).map(([k, v]) => row(k, v)).join('') || empty('Aucune préférence enregistrée.'), btn('preference', 'Ajouter', '', true)) }</div>${ panel('Budget disponible', spend()) }</div>`;
    }
    let generation = 0, lastTelegramContent = null;
    function readingOrEditing() {
        return $('#dialog').open || document.activeElement?.matches('textarea,input,select')
            || document.querySelector('#content details[open], #event-filters[data-dirty]');
    }
    async function render(background = false) {
        const renderId = ++generation;
        const [page, id, sub] = route();
        const title = page === 'work' ? 'Document de mission' : pages[page] || pages.today;
        $('#title').textContent = title;
        $('#crumb').textContent = title;
        $('#today-date').textContent = date(state.now, {
            weekday: 'long',
            day: 'numeric',
            month: 'long'
        });
        for (const a of document.querySelectorAll('#nav a'))
            a.toggleAttribute('aria-current', a.hash === '#' + page);
        $('#actions').innerHTML = {
            today: btn('project', '＋ Nouveau projet'),
            projects: btn('project', '＋ Nouveau projet'),
            rooms: btn('room', '＋ Nouveau salon'),
            agenda: btn('slot', '＋ Créneau'),
            agents: btn('agent', '＋ Assistant')
        }[page] || '';
        const content = await (() => {
            switch (page) {
            case 'work':
                return request('/api/work?id=' + encodeURIComponent(id)).then(w => panel(w.title, '<p class="prose">' + esc(w.content) + '</p>' + (w.sources ? row('Sources', w.sources) : ''), w.project ? anchor('projects/' + w.project, 'Projet') : ''));
            case 'projects':
                return projects(id, sub);
            case 'rooms':
                return rooms(id);
            case 'telegram':
                return telegram();
            case 'agenda':
                return panel('Les deux prochaines semaines', slots(state.agenda, true));
            case 'agents':
                return agents();
            case 'activity':
                return activity();
            case 'settings':
                return settings();
            default:
                return home();
            }
        })();
        if (renderId !== generation || (background && readingOrEditing()))
            return false;
        if (page === 'telegram' && content === lastTelegramContent)
            return true;
        lastTelegramContent = page === 'telegram' ? content : null;
        $('#content').innerHTML = content;
        $('#content').setAttribute('aria-busy', 'false');
        const flow = $('.flow');
        if (flow)
            flow.scrollTop = flow.scrollHeight;
        return true;
    }
    async function refresh(force = false) {
        if (loading) {
            requestedRefresh = requestedRefresh || force;
            return;
        }
        loading = true;
        try {
            const data = await request('/api/state?events=preview');
            const fingerprint = JSON.stringify({
                ...data,
                now: null
            });
            state = data;
            if (force || !readingOrEditing() && (signature !== fingerprint || route()[0] === 'telegram')) {
                if (await render(!force))
                    signature = fingerprint;
            }
        } catch (e) {
            notify(e.message);
        } finally {
            loading = false;
            if (requestedRefresh) {
                requestedRefresh = false;
                refresh(true);
            }
        }
    }
    function formFor(kind, id) {
        const s = state;
        const encoded = id.split('|');
        const a = s.agents[id], p = s.projects[id];
        const submit = (name, preset = {}) => async args => {
            await action(name, {
                ...args,
                ...preset
            });
        };
        switch (kind) {
        case 'project':
            modal(p ? 'Modifier le projet' : 'Nouveau projet', field('title', 'Nom du projet', p?.title) + field('goal', 'Objectif', p?.goal, 'textarea') + field('notes', 'Notes', p?.notes, 'textarea', false), async args => {
                const r = await action('project', {
                    ...args,
                    ...p ? { id } : {}
                });
                location.hash = 'projects/' + r.project;
            });
            break;
        case 'session':
            modal('Consigner une séance', field('summary', 'Travail réalisé et suite proposée', '', 'textarea') + field('lesson', 'Identifiant de leçon (facultatif)', encoded[1] || '', 'text', false) + select('status', 'État', {
                acquis: 'Acquis',
                a_revoir: 'À revoir',
                bloque: 'Bloqué',
                en_cours: 'En cours'
            }, 'en_cours'), submit('session', { project: encoded[0] }));
            break;
        case 'agent':
            modal(a ? 'Configurer ' + a.name : 'Nouvel assistant', field('name', 'Nom', a?.name) + field('role', 'Rôle', a?.role, 'textarea') + modelFields(a?.model || s.settings.default), submit('agent', a ? { id } : {}));
            break;
        case 'room':
            modal('Nouveau salon', field('name', 'Nom du salon') + select('agent', 'Assistant', Object.fromEntries(Object.entries(s.agents).map(([k, v]) => [
                k,
                v.name
            ])), 'master'), async args => {
                location.hash = 'rooms/' + await action('room', args);
            });
            break;
        case 'settings':
            modal('Réglages de l’atelier', field('cap', 'Plafond commun (USD)', String(s.settings.cap / 1000000)) + select('period', 'Période', {
                day: 'Jour',
                month: 'Mois'
            }, s.settings.period) + modelFields(s.settings.default), async args => action('settings', {
                ...args,
                default: args.model
            }));
            break;
        case 'reconcile':
            modal('Rapprocher la dépense', '<p>Reporte le montant confirmé par ton fournisseur pour cet appel, en USD.</p>' + field('amount', 'Montant confirmé'), submit('reconcile', { id }));
            break;
        case 'preference':
            modal('Préférence durable', field('key', 'Sujet') + field('value', 'Préférence', '', 'textarea'), submit('preference'));
            break;
        case 'slot':
            modal('Nouveau créneau', field('title', 'Activité') + field('start', 'Début · ' + s.timezone, '', 'datetime-local') + select('repeat', 'Répétition', {
                once: 'Une seule fois',
                daily: 'Tous les jours',
                weekly: 'Chaque semaine'
            }, 'once') + select('project', 'Projet', {
                '': 'Aucun',
                ...Object.fromEntries(Object.entries(s.projects).map(([k, v]) => [
                    k,
                    v.title
                ]))
            }, ''), submit('slot'));
            break;
        case 'postpone':
            modal('Reporter cette occurrence', field('start', 'Nouvel horaire', encoded[1], 'datetime-local'), submit('postpone', {
                id: encoded[0],
                original: encoded[1]
            }));
            break;
        case 'token':
            modal('Clé MCP de ' + a.name, '<p>Générer une clé remplace la clé MCP précédente de cet agent.</p>', async () => {
                const token = await action('token', { agent: id });
                $('#dialog').close();
                modal('Copier la clé MCP', `<label>Clé affichée une seule fois<input readonly value="${ esc(token) }"></label>`, async () => {
                });
                return false;
            });
            break;
        }
    }
    document.addEventListener('click', e => {
        if (e.target.closest('[data-close]')) {
            $('#dialog').close();
            return;
        }
        const b = e.target.closest('[data-action]');
        if (b && state)
            formFor(b.dataset.action, b.dataset.id || '');
    });
    document.addEventListener('change', e => {
        if(e.target.id === 'usage-period'){
            usagePeriod = e.target.value;
            render().catch(err=>notify(err.message));
        }
        if (e.target.name === 'provider')
            $('#fields select[name=model]').innerHTML = options(modelOptions(e.target.value), '');
    });
    document.addEventListener('input', e => {
        if (e.target.form?.id === 'event-filters')
            e.target.form.dataset.dirty = 'true';
        if (e.target.closest('.composer'))
            drafts.set(e.target.closest('form').dataset.draft, e.target.value);
    });
    document.addEventListener('submit', async e => {
        e.preventDefault();
        if (e.target.id === 'event-filters') {
            const query = new URLSearchParams();
            for (const [key, value] of new FormData(e.target)) {
                if (value.trim())
                    query.set(key,value.trim());
            }
            delete e.target.dataset.dirty;
            location.hash = query.size ? 'activity?' + query.toString() : 'activity';
            return;
        }
        if (busy)
            return;
        const form = e.target;
        const args = Object.fromEntries([...new FormData(form)].filter(([, v]) => v !== ''));
        busy = true;
        const button = form.querySelector('button[type=submit]');
        button.disabled = true;
        try {
            if (form.id === 'form') {
                const done = await formSubmit(args);
                if (done !== false) {
                    $('#dialog').close();
                    notify('Enregistré.');
                }
            } else if (form.matches('.composer')) {
                const key = form.dataset.room + '|' + args.text;
                if (!pendingMessages.has(key))
                    pendingMessages.set(key, crypto.randomUUID());
                await action('message', {
                    room: form.dataset.room,
                    text: args.text,
                    request_id: pendingMessages.get(key)
                });
                pendingMessages.delete(key);
                drafts.delete(form.dataset.draft);
                location.hash = 'rooms/' + form.dataset.room;
            }
            await refresh(true);
        } catch (err) {
            if (form.id === 'form')
                $('.form-error').textContent = err.message;
            else
                notify(err.message);
        } finally {
            busy = false;
            button.disabled = false;
        }
    });
    window.addEventListener('hashchange', () => {
        if (state)
            render().catch(e => notify(e.message));
    });
    refresh(true);
    setInterval(() => {
        if (!document.hidden && !busy)
            refresh();
    }, 3000);
}());
