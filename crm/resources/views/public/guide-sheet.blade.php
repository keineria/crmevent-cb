<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="format-detection" content="telephone=no">
    <title>{{ $trip->name }} · Hoja del guía</title>
    <style>
        :root { --bg: #FAF8F4; --card: #FFFFFF; --text: #1C1A17; --muted: #57524A; --primary: #2F5D2A; --on-primary: #FFFFFF; --border: #DAD3C6; --done: #EAF1E2; --warn: #8A3B00; --warn-bg: #FFF1E0; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #141311; --card: #1E1C19; --text: #F3EFE8; --muted: #B3AA9C; --primary: #7CC46A; --on-primary: #10200D; --border: #3B362F; --done: #1D2A19; --warn: #FFB877; --warn-bg: #36240F; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 17px/1.45 Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        [hidden] { display: none !important; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 0 16px 48px; }
        header.top { position: sticky; top: 0; z-index: 2; background: var(--bg); border-bottom: 1px solid var(--border); }
        header.top .wrap { padding-top: 14px; padding-bottom: 12px; }
        h1 { font-size: 21px; line-height: 1.25; margin: 0; }
        .when { color: var(--muted); font-size: 15px; margin: 2px 0 10px; }
        .count { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; }
        .count strong { font-size: 19px; font-variant-numeric: tabular-nums; }
        .status { font-size: 14px; color: var(--muted); text-align: right; }
        .status.pending { color: var(--warn); font-weight: 600; }
        .tools { display: flex; gap: 8px; margin: 16px 0; }
        .tools button { flex: 1; min-height: 44px; border: 1px solid var(--border); border-radius: 10px; background: var(--card); color: var(--text); font: inherit; font-size: 16px; }
        .tools button[aria-pressed="true"] { background: var(--primary); border-color: var(--primary); color: var(--on-primary); font-weight: 600; }
        .meals { color: var(--muted); font-size: 15px; margin: 0 0 16px; }
        ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 12px; }
        li { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 14px; }
        li.done { background: var(--done); }
        .row { display: flex; gap: 12px; align-items: flex-start; justify-content: space-between; }
        h2 { font-size: 18px; line-height: 1.3; margin: 0; }
        .meal { color: var(--muted); font-size: 15px; margin: 2px 0 0; }
        .arrive { flex: none; min-width: 104px; min-height: 48px; border-radius: 10px; border: 2px solid var(--primary); background: transparent; color: var(--primary); font: inherit; font-weight: 700; }
        li.done .arrive { background: var(--primary); color: var(--on-primary); }
        .arrive:disabled { opacity: .75; }
        .allergy { background: var(--warn-bg); color: var(--warn); font-weight: 700; border-radius: 8px; padding: 8px 10px; margin: 10px 0 0; }
        .calls { display: grid; gap: 8px; margin-top: 12px; }
        .calls a { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 44px; padding: 6px 12px; border: 1px solid var(--border); border-radius: 10px; color: var(--text); text-decoration: none; }
        .calls a b { font-weight: 600; }
        .calls span { color: var(--muted); font-size: 15px; font-variant-numeric: tabular-nums; text-align: right; }
        .none { color: var(--muted); font-size: 15px; margin: 10px 0 0; }
        button:focus-visible, a:focus-visible { outline: 3px solid var(--primary); outline-offset: 2px; }
        .notice { border: 1px solid var(--border); border-radius: 14px; background: var(--card); padding: 20px; margin-top: 24px; }
        .foot { color: var(--muted); font-size: 14px; margin-top: 24px; }
    </style>
</head>
<body>
    <header class="top">
        <div class="wrap">
            <h1>{{ $trip->name }}</h1>
            <p class="when">{{ $when }}</p>
            <div class="count" id="summary">
                <strong id="count"></strong>
                <span class="status" id="status" role="status"></span>
            </div>
        </div>
    </header>
    <main class="wrap">
        <div id="closed" class="notice" hidden>Este enlace ya no está activo. Pide uno nuevo a la organización.</div>
        <div id="sheet">
            <div class="tools" role="group" aria-label="Qué personas mostrar">
                <button type="button" id="show-all" aria-pressed="true">Todos</button>
                <button type="button" id="show-missing" aria-pressed="false">Faltan</button>
            </div>
            <p class="meals" id="meals"></p>
            <ul id="people"></ul>
            <p class="foot">La lista queda guardada en este celular y funciona sin señal. Las llegadas se envían solas cuando vuelve el internet. No compartas este enlace: trae datos personales.</p>
        </div>
    </main>

    <script>
        (() => {
            const state = {{ Illuminate\Support\Js::from($state) }};
            const KEY = `guia:${state.token}`;
            const $ = (id) => document.getElementById(id);
            const clock = new Intl.DateTimeFormat('es-CO', { hour: 'numeric', minute: '2-digit', timeZone: 'America/Bogota' });
            let people = state.people;
            let onlyMissing = false;
            let sending = false;
            let saved = false;

            // Arrivals ticked here and not yet received by the CRM: seat id => { arrived, at }.
            let queue = {};
            try { queue = JSON.parse(localStorage.getItem(KEY)) || {}; } catch (e) { queue = {}; }
            const keep = () => { try { localStorage.setItem(KEY, JSON.stringify(queue)); } catch (e) { /* private mode: stays in memory */ } };

            const el = (tag, props = {}, ...children) => {
                const node = Object.assign(document.createElement(tag), props);
                node.append(...children.filter((c) => c !== null));
                return node;
            };
            const digits = (phone) => phone.replace(/[^\d+]/g, '');
            const arrived = (p) => (queue[p.id] ? queue[p.id].arrived : p.arrived);

            function card(p) {
                const done = arrived(p);
                const at = queue[p.id] ? queue[p.id].at : p.at;
                const button = el('button', { type: 'button', className: 'arrive', textContent: done ? `Llegó ${clock.format(new Date(at))}` : 'Llegó', disabled: p.locked && !queue[p.id] });
                button.setAttribute('aria-pressed', done);
                button.setAttribute('aria-label', done ? `${p.name} ya llegó. Tocar para deshacer` : `Marcar que llegó ${p.name}`);
                button.onclick = () => {
                    if (done && !confirm(`¿Quitar la llegada de ${p.name}?`)) return;
                    queue[p.id] = { arrived: !done, at: new Date().toISOString() };
                    keep();
                    render();
                    send();
                };

                const calls = el('div', { className: 'calls' });
                if (p.whatsapp) calls.append(el('a', { href: `https://wa.me/${digits(p.whatsapp).replace('+', '')}` }, el('b', { textContent: 'WhatsApp' }), el('span', { textContent: p.whatsapp })));
                if (p.emergency) {
                    calls.append(el('a', { href: `tel:${digits(p.emergency.phone)}` },
                        el('b', { textContent: 'Emergencia' }),
                        el('span', { textContent: [p.emergency.name, p.emergency.phone].filter(Boolean).join(' · ') })));
                }

                return el('li', { className: done ? 'done' : '' },
                    el('div', { className: 'row' },
                        el('div', {}, el('h2', { textContent: p.name }), p.meal ? el('p', { className: 'meal', textContent: `Comida ${p.meal.toLowerCase()}` }) : null),
                        button),
                    p.allergies ? el('p', { className: 'allergy', textContent: `Alergia: ${p.allergies}` }) : null,
                    calls,
                    p.emergency ? null : el('p', { className: 'none', textContent: 'Sin contacto de emergencia. Pregúntalo al llegar.' }));
            }

            function render() {
                const total = people.length;
                const here = people.filter(arrived).length;
                $('count').textContent = `${here} de ${total} llegaron`;
                $('show-missing').textContent = `Faltan ${total - here}`;
                $('show-all').textContent = `Todos ${total}`;
                $('show-all').setAttribute('aria-pressed', !onlyMissing);
                $('show-missing').setAttribute('aria-pressed', onlyMissing);
                const list = people.filter((p) => !onlyMissing || !arrived(p));
                $('people').replaceChildren(...(list.length ? list.map(card) : [el('li', { textContent: total ? 'Ya llegaron todos.' : 'Nadie inscrito con pedido pagado.' })]));

                const waiting = Object.keys(queue).length;
                $('status').className = `status${waiting ? ' pending' : ''}`;
                $('status').textContent = waiting
                    ? (navigator.onLine && sending ? 'Enviando…' : `${waiting} por enviar`)
                    : navigator.onLine ? (saved ? 'Guardada en este celular' : '') : 'Sin señal';
            }

            async function remember() {
                if (!('caches' in window) || !navigator.serviceWorker) return;
                try {
                    await (await caches.open('guia-v1')).add(location.pathname);
                    saved = true;
                    render();
                } catch (e) { /* no signal right now: the last saved copy stays */ }
            }

            async function close() {
                queue = {};
                localStorage.removeItem(KEY);
                people = [];
                if ('caches' in window) (await caches.open('guia-v1')).delete(location.pathname);
                $('sheet').hidden = true;
                $('summary').hidden = true;
                $('closed').hidden = false;
            }

            async function send() {
                const ids = Object.keys(queue);
                if (sending || !ids.length) return;
                const batch = { ...queue };
                sending = true;
                render();
                try {
                    const response = await fetch(state.syncUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                        body: JSON.stringify({ changes: ids.map((id) => ({ id: Number(id), ...batch[id] })) }),
                    });
                    if (response.status === 404 || response.status === 410) return await close();
                    if (response.ok) {
                        people = (await response.json()).people;
                        // A tick changed while this was travelling goes in the next batch.
                        for (const id of ids) if (queue[id] && queue[id].at === batch[id].at) delete queue[id];
                        keep();
                        remember();
                    }
                } catch (e) { /* no signal: it stays in the queue */ } finally {
                    sending = false;
                    render();
                }
            }

            $('show-all').onclick = () => { onlyMissing = false; render(); };
            $('show-missing').onclick = () => { onlyMissing = true; render(); };
            $('meals').textContent = Object.keys(state.meals).length ? `Comidas: ${Object.entries(state.meals).map(([m, n]) => `${n} ${m.toLowerCase()}`).join(', ')}.` : '';

            if (new Date(state.expires) < new Date()) return close();

            window.addEventListener('online', () => { render(); send(); });
            window.addEventListener('offline', render);
            document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && send());
            setInterval(send, 30000);

            if (navigator.serviceWorker) {
                navigator.serviceWorker.register('/guia/sw.js', { scope: '/guia/' }).then(() => navigator.serviceWorker.ready).then(remember).catch(() => {});
            }
            render();
            send();
        })();
    </script>
</body>
</html>
