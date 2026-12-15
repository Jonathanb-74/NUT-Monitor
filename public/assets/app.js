/* NUT Monitor — tableau de bord (JS vanilla, sans build). */
'use strict';

(() => {
    const boot = JSON.parse(document.getElementById('boot').textContent);
    const TZ = boot.timezone;
    const REFRESH_MS = 30000;
    const multi = boot.ups.length > 1;
    const labels = Object.fromEntries(boot.ups.map((u) => [u.ident, u.label]));

    const state = {
        tab: 'dashboard',
        period: '24h',
        chartUps: boot.ups[0]?.ident ?? null,
        eventsUps: '',
        eventsPage: 1,
        detailsUps: boot.ups[0]?.ident ?? null,
    };

    const $ = (sel, root = document) => root.querySelector(sel);

    // ------------------------------------------------------------------
    // Mise en forme (français, fuseau de la configuration)
    // ------------------------------------------------------------------

    const dfFull = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, dateStyle: 'short', timeStyle: 'medium' });
    const dfTime = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
    const dfDayTime = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, weekday: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    const dfDay = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, day: '2-digit', month: '2-digit' });
    const dfMonth = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, month: 'short', year: '2-digit' });
    const nf = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });

    const fmtDate = (ts) => (ts ? dfFull.format(new Date(ts * 1000)) : '—');
    const fmtNum = (v, unit = '') => (v === null || v === undefined ? '—' : nf.format(v) + (unit ? '\u202f' + unit : ''));

    /** Durée lisible : « 45 s », « 3 min 12 s », « 1 h 05 min », « 2 j 4 h ». */
    function fmtDuration(sec) {
        if (sec === null || sec === undefined) return '—';
        sec = Math.max(0, Math.round(sec));
        if (sec < 60) return `${sec} s`;
        const m = Math.floor(sec / 60);
        if (sec < 600) return `${m} min ${sec % 60} s`;
        if (sec < 3600) return `${m} min`;
        const h = Math.floor(sec / 3600);
        if (sec < 86400) return `${h} h ${String(m % 60).padStart(2, '0')} min`;
        return `${Math.floor(sec / 86400)} j ${h % 24} h`;
    }

    /** Autonomie : « 52 min » ou « 1 h 13 min ». */
    function fmtRuntime(sec) {
        if (sec === null || sec === undefined) return '—';
        const m = Math.round(sec / 60);
        return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')} min`;
    }

    function fmtAgo(ts, now) {
        if (!ts) return '';
        return `il y a ${fmtDuration(now - ts)}`;
    }

    // ------------------------------------------------------------------
    // Accès API et erreurs
    // ------------------------------------------------------------------

    async function api(params) {
        const res = await fetch('api.php?' + new URLSearchParams(params), { cache: 'no-store' });
        const data = await res.json().catch(() => null);
        if (!res.ok) throw new Error(data?.error || `Erreur HTTP ${res.status}`);
        return data;
    }

    const apiError = $('#api-error');
    function showError(err) {
        apiError.textContent = 'Impossible de charger les données : ' + err.message;
        apiError.hidden = false;
    }
    function clearError() {
        apiError.hidden = true;
    }

    function el(tag, props = {}, ...children) {
        const node = document.createElement(tag);
        Object.assign(node, props);
        for (const c of children) node.append(c);
        return node;
    }

    // ------------------------------------------------------------------
    // Onglets
    // ------------------------------------------------------------------

    const TABS = { '#tableau-de-bord': 'dashboard', '#evenements': 'events', '#details': 'details' };

    function setTab() {
        state.tab = TABS[location.hash] ?? 'dashboard';
        for (const name of ['dashboard', 'events', 'details']) {
            $(`#tab-${name}`).hidden = name !== state.tab;
        }
        document.querySelectorAll('header nav a').forEach((a) => {
            a.classList.toggle('active', a.dataset.tab === state.tab);
        });
        if (state.tab === 'events') return loadEvents();
        if (state.tab === 'details') return loadDetails();
        return loadSeries();
    }

    // ------------------------------------------------------------------
    // État des onduleurs
    // ------------------------------------------------------------------

    async function loadStatus() {
        const data = await api({ action: 'status' });
        for (const ups of data.ups) updateCard(ups, data.now);
        $('#refresh-info').textContent = 'Actualisé à ' + dfTime.format(new Date(data.now * 1000))
            + ' · rafraîchissement auto toutes les 30 s';
    }

    function updateCard(ups, now) {
        const card = document.querySelector(`.card[data-ups="${CSS.escape(ups.ident)}"]`);
        if (!card) return;
        const f = (name) => $(`[data-field="${name}"]`, card);

        card.className = `panel card level-${ups.level}`;

        const pill = f('status');
        pill.className = `pill level-${ups.level}`;
        pill.textContent = ups.stale ? 'Pas de données récentes' : ups.status_label;
        pill.title = ups.status ? `ups.status = ${ups.status}` : '';

        f('model').textContent = ups.model ?? '\u00a0';

        // Jauge batterie : rouge sous le seuil bas, orange sous 50 %.
        const charge = ups.battery_charge;
        const low = ups.battery_charge_low;
        f('charge').textContent = fmtNum(charge, '%');
        const bar = f('charge-bar');
        bar.style.width = `${Math.min(100, Math.max(0, charge ?? 0))}%`;
        bar.classList.toggle('low', charge !== null && charge <= (low ?? 20));
        bar.classList.toggle('mid', charge !== null && charge > (low ?? 20) && charge < 50);
        const mark = f('charge-low-mark');
        mark.hidden = low === null;
        if (low !== null) mark.style.left = `${low}%`;
        f('charge-low').textContent = low !== null ? `Seuil bas : ${fmtNum(low, '%')}` : '';

        f('runtime').textContent = fmtRuntime(ups.battery_runtime);
        f('load').textContent = fmtNum(ups.ups_load, '%')
            + (ups.power_va !== null ? ` (≈ ${fmtNum(ups.power_va, 'VA')})` : '');

        for (const [field, key] of [['input-voltage', 'input_voltage'], ['output-voltage', 'output_voltage']]) {
            const dd = f(field);
            dd.textContent = fmtNum(ups[key], 'V');
            dd.title = ups[key] === null ? 'Non fourni par cet onduleur' : '';
        }

        f('updated').textContent = ups.last_success_ts
            ? `${fmtDate(ups.last_success_ts)} (${fmtAgo(ups.last_success_ts, now)})`
            : 'jamais';

        const err = f('error');
        let message = '';
        if (ups.stale) {
            message = ups.last_attempt_ts
                ? `Aucune collecte depuis ${fmtDuration(now - ups.last_attempt_ts)} : le démon de collecte est-il démarré ?`
                : "Aucune collecte pour l'instant : le démon de collecte est-il démarré ?";
        } else if (ups.reachable === false) {
            message = 'Injoignable : ' + (ups.last_error ?? 'erreur inconnue');
        }
        err.textContent = message;
        err.hidden = message === '';
    }

    // ------------------------------------------------------------------
    // Statistiques
    // ------------------------------------------------------------------

    async function loadStats() {
        const data = await api({ action: 'stats' });
        const box = $('#stats');
        const tiles = [];
        for (const s of data.ups) {
            const prefix = multi ? `${s.label} — ` : '';
            tiles.push(
                tile(String(s.outages), `${prefix}coupure${s.outages > 1 ? 's' : ''} secteur`),
                tile(s.battery_time ? fmtDuration(s.battery_time) : '0', `${prefix}temps total sur batterie`),
                tile(s.longest_outage ? fmtDuration(s.longest_outage) : '—', `${prefix}plus longue coupure`),
            );
        }
        box.replaceChildren(...tiles);
    }

    function tile(value, label) {
        return el('div', { className: 'panel stat' },
            el('div', { className: 'value', textContent: value }),
            el('div', { className: 'label', textContent: label }));
    }

    // ------------------------------------------------------------------
    // Graphiques
    // ------------------------------------------------------------------

    const css = getComputedStyle(document.documentElement);
    const color = (name) => css.getPropertyValue(name).trim();

    // Graduations de l'axe des temps selon la période.
    const AXIS = {
        '1h':  { step: 600,        fmt: (d) => dfTime.format(d) },
        '3h':  { step: 1800,       fmt: (d) => dfTime.format(d) },
        '6h':  { step: 3600,       fmt: (d) => dfTime.format(d) },
        '24h': { step: 3 * 3600,   fmt: (d) => dfTime.format(d) },
        '7d':  { step: 86400,      fmt: (d) => dfDayTime.format(d).replace(/ \d\d:\d\d$/, '') },
        '30d': { step: 5 * 86400,  fmt: (d) => dfDay.format(d) },
        '1y':  { step: 30 * 86400, fmt: (d) => dfMonth.format(d) },
    };

    const CHARTS = {
        battery: {
            canvas: 'chart-battery',
            series: [{ key: 'battery_charge', label: 'Charge batterie', color: '--series-1', unit: '%' }],
            y: { min: 0, max: 100 },
        },
        load: {
            canvas: 'chart-load',
            series: [{ key: 'ups_load', label: 'Charge onduleur', color: '--series-1', unit: '%' }],
            y: { beginAtZero: true, suggestedMax: 25 },
        },
        voltage: {
            canvas: 'chart-voltage',
            series: [
                { key: 'input_voltage', label: 'Entrée', color: '--series-1', unit: 'V' },
                { key: 'output_voltage', label: 'Sortie', color: '--series-2', unit: 'V' },
            ],
            y: { suggestedMin: 220, suggestedMax: 245 },
        },
        runtime: {
            canvas: 'chart-runtime',
            series: [{ key: 'battery_runtime', label: 'Autonomie', color: '--series-1', unit: 'min', scale: 1 / 60 }],
            y: { beginAtZero: true },
        },
    };

    const charts = {};

    function createCharts() {
        Chart.defaults.font.family = css.getPropertyValue('font-family');
        Chart.defaults.color = color('--text-2');

        for (const [name, def] of Object.entries(CHARTS)) {
            charts[name] = new Chart(document.getElementById(def.canvas), {
                type: 'line',
                data: {
                    datasets: def.series.map((s) => ({
                        label: s.label,
                        data: [],
                        borderColor: color(s.color),
                        backgroundColor: color(s.color),
                        borderWidth: 2,
                        pointRadius: 0,
                        pointHoverRadius: 4,
                        pointHitRadius: 8,
                        spanGaps: false,
                        unit: s.unit,
                    })),
                },
                options: {
                    animation: false,
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    scales: {
                        x: {
                            type: 'linear',
                            bounds: 'data',
                            grid: { color: color('--grid') },
                            border: { color: color('--axis') },
                            ticks: {
                                includeBounds: false,
                                maxRotation: 0,
                                autoSkipPadding: 12,
                                callback: (v) => AXIS[state.period].fmt(new Date(v * 1000)),
                            },
                        },
                        y: {
                            ...def.y,
                            grid: { color: color('--grid') },
                            border: { display: false },
                            ticks: { callback: (v) => nf.format(v) },
                        },
                    },
                    plugins: {
                        legend: { display: false, labels: { boxWidth: 12, boxHeight: 2 } },
                        tooltip: {
                            callbacks: {
                                title: (items) => (items.length ? fmtDate(items[0].parsed.x) : ''),
                                label: (item) => `${item.dataset.label} : ${fmtNum(item.parsed.y, item.dataset.unit)}`,
                            },
                        },
                    },
                },
            });
        }
    }

    async function loadSeries() {
        if (!state.chartUps) return;
        const data = await api({ action: 'series', ups: state.chartUps, period: state.period });
        const axis = AXIS[state.period];

        for (const [name, def] of Object.entries(CHARTS)) {
            const chart = charts[name];
            let visible = 0;

            def.series.forEach((s, i) => {
                const points = data.points.map((p) => ({
                    x: p.t,
                    y: p[s.key] === null ? null : p[s.key] * (s.scale ?? 1),
                }));
                const hasData = points.some((p) => p.y !== null);
                chart.data.datasets[i].data = points;
                chart.data.datasets[i].hidden = !hasData;
                if (hasData) visible++;
            });

            chart.options.scales.x.min = data.from;
            chart.options.scales.x.max = data.to;
            chart.options.scales.x.ticks.stepSize = axis.step;
            // Légende seulement quand plusieurs séries sont réellement affichées.
            chart.options.plugins.legend.display = visible > 1;
            chart.options.plugins.legend.labels.filter = (item) => !chart.data.datasets[item.datasetIndex].hidden;
            chart.update();

            $('.empty', chart.canvas.parentNode).hidden = visible > 0;
        }

        // L'onduleur ne fournit pas la tension d'entrée : on le signale.
        const hasInput = data.points.some((p) => p.input_voltage !== null);
        const hasOutput = data.points.some((p) => p.output_voltage !== null);
        const note = $('#voltage-note');
        note.hidden = hasInput || !hasOutput;
        note.textContent = 'Tension d\'entrée non fournie par cet onduleur : seule la tension de sortie est tracée.';

        const stepLabel = data.step <= boot.interval ? 'mesures brutes' : `moyennes par ${fmtDuration(data.step)}`;
        $('#chart-info').textContent = `${data.points.length} points (${stepLabel})`;
    }

    // ------------------------------------------------------------------
    // Événements
    // ------------------------------------------------------------------

    const SEVERITY = { critical: 'Critique', warning: 'Alerte', info: 'Info' };

    async function loadEvents() {
        const params = { action: 'events', page: state.eventsPage };
        if (state.eventsUps) params.ups = state.eventsUps;
        const data = await api(params);
        state.eventsPage = data.page;

        const rows = data.items.map((ev) => {
            const tr = el('tr', { className: `sev-${ev.severity}` });
            tr.append(el('td', { className: 'num', textContent: fmtDate(ev.ts) }));
            if (multi) tr.append(el('td', { textContent: ev.ups_label }));
            tr.append(el('td', {},
                el('div', { className: `sev sev-label-${ev.severity}`, textContent: SEVERITY[ev.severity] ?? ev.severity }),
                el('div', { textContent: ev.message })));
            tr.append(el('td', {
                className: 'code',
                textContent: (ev.old_status ?? '—') + ' → ' + (ev.new_status ?? '—'),
            }));
            const dur = el('td', { className: 'num' });
            if (ev.duration !== null) {
                if (ev.ongoing) {
                    dur.append(el('span', { className: 'ongoing', textContent: 'En cours' }), ` (${fmtDuration(ev.duration)})`);
                } else {
                    dur.textContent = fmtDuration(ev.duration);
                }
            }
            tr.append(dur);
            return tr;
        });

        if (rows.length === 0) {
            const td = el('td', { className: 'muted', textContent: 'Aucun événement enregistré.' });
            td.colSpan = multi ? 5 : 4;
            rows.push(el('tr', {}, td));
        }
        $('#events-body').replaceChildren(...rows);
        $('#events-count').textContent = `${data.total} événement${data.total > 1 ? 's' : ''}`;
        $('#events-page').textContent = `Page ${data.page} / ${data.pages}`;
        $('#events-prev').disabled = data.page <= 1;
        $('#events-next').disabled = data.page >= data.pages;
    }

    // ------------------------------------------------------------------
    // Détails
    // ------------------------------------------------------------------

    async function loadDetails() {
        if (!state.detailsUps) return;
        const data = await api({ action: 'details', ups: state.detailsUps });
        const rows = Object.entries(data.vars).map(([name, value]) =>
            el('tr', {}, el('td', { className: 'code', textContent: name }), el('td', { textContent: value })));
        if (rows.length === 0) {
            const td = el('td', { className: 'muted', textContent: 'Aucun relevé disponible pour cet onduleur.' });
            td.colSpan = 2;
            rows.push(el('tr', {}, td));
        }
        $('#details-body').replaceChildren(...rows);
        $('#details-info').textContent = data.ts ? `Relevé du ${fmtDate(data.ts)} · ${rows.length} variables` : '';
    }

    // ------------------------------------------------------------------
    // Branchements
    // ------------------------------------------------------------------

    /** Exécute un chargement et affiche l'erreur éventuelle. */
    const run = (fn) => fn().then(clearError, showError);

    $('#period').addEventListener('click', (e) => {
        const btn = e.target.closest('button[data-period]');
        if (!btn) return;
        state.period = btn.dataset.period;
        document.querySelectorAll('#period button').forEach((b) => b.classList.toggle('active', b === btn));
        run(loadSeries);
    });
    $('#chart-ups')?.addEventListener('change', (e) => { state.chartUps = e.target.value; run(loadSeries); });
    $('#events-ups')?.addEventListener('change', (e) => { state.eventsUps = e.target.value; state.eventsPage = 1; run(loadEvents); });
    $('#details-ups')?.addEventListener('change', (e) => { state.detailsUps = e.target.value; run(loadDetails); });
    $('#events-prev').addEventListener('click', () => { state.eventsPage--; run(loadEvents); });
    $('#events-next').addEventListener('click', () => { state.eventsPage++; run(loadEvents); });
    window.addEventListener('hashchange', () => run(setTab));

    function refresh() {
        const jobs = [loadStatus()];
        if (state.tab === 'dashboard') {
            jobs.push(loadStats());
            // Périodes courtes : la courbe avance à chaque rafraîchissement.
            if (['1h', '3h', '6h', '24h'].includes(state.period)) jobs.push(loadSeries());
        }
        if (state.tab === 'events' && state.eventsPage === 1) jobs.push(loadEvents());
        return Promise.all(jobs);
    }

    createCharts();
    run(() => Promise.all([setTab(), loadStatus(), loadStats()]));
    setInterval(() => run(refresh), REFRESH_MS);
})();
