// Banking – kleines Skript ohne Abhängigkeiten (CSP: nur Skripte von 'self').

// Installierbare Web-App: Service Worker registrieren (cacht nur Design-Dateien, nie Bankdaten).
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
    });
}

// Bankzugang: während der Umschaltung den Status abfragen und die Seite neu laden, sobald sie fertig ist.
document.addEventListener('DOMContentLoaded', () => {
    const el = document.querySelector('[data-bankmode]');
    if (!el) {
        return;
    }
    const initial = el.dataset.bankmode;
    const url = el.dataset.statusUrl;
    // Nur während der Umschaltung abfragen: eine Dauerabfrage hielte die Sitzung ewig offen (kein Logout nach 60 Minuten).
    if (initial !== 'switching') {
        return;
    }
    const poll = async () => {
        try {
            const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
            if (res.redirected || !res.ok) {
                window.location.reload();
                return;
            }
            const data = await res.json();
            if (data.mode !== initial) {
                window.location.reload();
                return;
            }
        } catch (e) {
            // Netzwerkfehler: einfach weiter versuchen
        }
        setTimeout(poll, 1500);
    };
    setTimeout(poll, 1500);
});

// Umsätze: Filter ändern lädt sofort neu, "Freier Zeitraum" blendet Von/Bis ein.
document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('form[data-autosubmit]');
    if (!form) {
        return;
    }
    form.querySelectorAll('[data-nojs]').forEach((b) => b.classList.add('sr-only'));
    const range = form.querySelector('[data-custom-range]');
    form.querySelectorAll('select').forEach((sel) => {
        sel.addEventListener('change', () => {
            if (sel.matches('[data-period]') && sel.value === 'frei') {
                range.hidden = false;
                range.querySelector('input')?.focus();
                return;
            }
            form.requestSubmit();
        });
    });
    range?.querySelectorAll('input').forEach((inp) => inp.addEventListener('change', () => {
        const [von, bis] = range.querySelectorAll('input');
        if (von.value || bis.value) {
            form.requestSubmit();
        }
    }));
});

// Umsätze: Klick zeigt die Details rechts, Kästchen/Strg+Klick/Umschalt+Klick wählen Zeilen für die Summe aus.
document.addEventListener('DOMContentLoaded', () => {
    const table = document.querySelector('[data-select-table]');
    const bar = document.querySelector('[data-selection-bar]');
    if (!table || !bar) {
        return;
    }
    const fmt = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' });
    const boxes = Array.from(table.querySelectorAll('tbody input[data-select]'));
    const rows = boxes.map((b) => b.closest('tr'));
    const all = table.querySelector('[data-select-all]');
    let last = null;

    const update = () => {
        let sum = 0; let inc = 0; let out = 0; let n = 0;
        boxes.forEach((b, i) => {
            rows[i].classList.toggle('is-selected', b.checked);
            if (!b.checked) {
                return;
            }
            const cents = parseInt(rows[i].dataset.amount, 10) || 0;
            n += 1; sum += cents;
            if (cents > 0) { inc += cents; } else { out += cents; }
        });
        bar.hidden = n === 0;
        document.body.classList.toggle('has-selection', n > 0);
        bar.querySelector('[data-sel-count]').textContent = n === 1 ? '1 Umsatz ausgewählt' : `${n} Umsätze ausgewählt`;
        bar.querySelector('[data-sel-in]').textContent = fmt.format(inc / 100);
        bar.querySelector('[data-sel-out]').textContent = fmt.format(out / 100);
        const total = bar.querySelector('[data-sel-sum]');
        total.textContent = (sum > 0 ? '+' : '') + fmt.format(sum / 100);
        total.classList.toggle('pos', sum > 0);
        total.classList.toggle('neg', sum < 0);
        all.checked = n > 0 && n === boxes.length;
        all.indeterminate = n > 0 && n < boxes.length;
    };
    const setRange = (from, to, checked) => {
        const [a, b] = [Math.min(from, to), Math.max(from, to)];
        for (let i = a; i <= b; i += 1) { boxes[i].checked = checked; }
    };
    const clear = () => { boxes.forEach((b) => { b.checked = false; }); last = null; update(); };

    // ---- Detailbereich ----
    const layout = document.querySelector('[data-tx-layout]');
    const panel = document.querySelector('[data-detail-panel]');
    const body = panel?.querySelector('[data-detail-body]');
    const toggle = document.querySelector('[data-detail-toggle]');
    const narrow = window.matchMedia('(max-width: 1099px)');
    const cache = new Map();
    let active = -1;
    let request = 0;

    const setOpen = (open, remember = true) => {
        if (!panel) {
            return;
        }
        panel.hidden = !open;
        layout.classList.toggle('has-detail', open);
        document.body.classList.toggle('detail-drawer', open && narrow.matches);
        toggle.setAttribute('aria-pressed', String(open));
        if (remember && !narrow.matches) {
            try { localStorage.setItem('banking.detail', open ? '1' : '0'); } catch (e) { /* privat */ }
        }
    };
    const show = async (i, focus = false) => {
        if (!panel || i < 0 || i >= rows.length) {
            return;
        }
        rows[active]?.classList.remove('is-active');
        active = i;
        rows[i].classList.add('is-active');
        if (focus) { rows[i].scrollIntoView({ block: 'nearest' }); }
        if (panel.hidden) { setOpen(true, !narrow.matches); }
        const url = rows[i].dataset.detailUrl;
        const id = ++request;
        let html = cache.get(url);
        if (!html) {
            panel.classList.add('is-loading');
            try {
                const res = await fetch(url, { credentials: 'same-origin', headers: { 'X-Banking-Request': 'fragment' } });
                if (res.redirected || !res.ok) {
                    if (res.redirected) { window.location.reload(); }
                    return;
                }
                html = await res.text();
                cache.set(url, html);
            } catch (e) {
                return;
            } finally {
                if (id === request) { panel.classList.remove('is-loading'); }
            }
        }
        if (id === request) {
            render(html);
            body.scrollTop = 0;
        }
    };
    const render = (html) => {
        body.innerHTML = html; // vom Server mit Twig-Escaping erzeugt, gleiche Herkunft
        wireDetail(body);
        window.initCombos?.(body);
    };
    // Kategorie-Formular im Detailbereich: per fetch speichern, Zeile in der Tabelle aktualisieren
    const wireDetail = (root) => {
        const form = root.querySelector('[data-cat-form]');
        if (!form) {
            return;
        }
        wireSplits(form);
        form.querySelector('[data-autosave-plain]')?.addEventListener('change', () => form.requestSubmit());
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const row = rows[active];
            const btn = form.querySelector('button[type=submit]');
            btn.disabled = true;
            try {
                const res = await fetch(form.action, {
                    method: 'POST', body: new FormData(form), credentials: 'same-origin',
                    headers: { 'X-Banking-Request': 'fragment' },
                });
                if (res.redirected) { window.location.reload(); return; }
                const html = await res.text();
                if (row) { cache.set(row.dataset.detailUrl, html); }
                render(html);
                if (res.ok && row) { updateRow(row, form); }
                if (res.ok && form.querySelector('[name=remember]:checked, [name=remember_pot]:checked')) {
                    cache.clear(); // andere Umsätze können jetzt eine neue Kategorie haben
                }
            } catch (err) {
                btn.disabled = false;
            }
        });
    };
    const updateRow = (row, form) => {
        const cell = row.querySelector('[data-cat-cell]');
        const art = body.querySelector('[data-detail-id]');
        if (!cell || !art) { return; }
        const sel = form.querySelector('select[name=category]');
        const opt = sel.selectedOptions[0];
        cell.replaceChildren();
        const chip = document.createElement('span');
        if (parseInt(art.dataset.splits, 10) > 0) {
            chip.className = 'cat-chip cat-split';
            chip.textContent = 'Aufgeteilt';
        } else if (sel.value) {
            const group = opt.parentElement.querySelector('option')?.value || sel.value;
            chip.className = `cat-chip cat-g-${group}`;
            chip.textContent = opt.textContent.replace(/ \(allgemein\)$/, '');
            chip.title = 'von Hand';
        }
        if (chip.textContent) { cell.append(chip); }
        JSON.parse(art.dataset.pots || '[]').forEach((name) => {
            const pot = document.createElement('span');
            pot.className = 'pot-chip';
            pot.title = 'Topf';
            pot.textContent = name;
            cell.append(pot);
        });
    };
    const fmtNum = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const wireSplits = (form) => {
        const box = form.querySelector('[data-split-rows]');
        const add = form.querySelector('[data-split-add]');
        const rest = form.querySelector('[data-split-rest]');
        if (!box) { return; }
        const total = parseInt(box.dataset.total, 10) || 0;
        const parse = (v) => {
            const m = String(v).trim().replace(/\s|€/g, '').match(/^(\d{1,3}(?:\.\d{3})+|\d+)(?:[,.](\d{1,2}))?$/);
            return m ? parseInt(m[1].replace(/\./g, ''), 10) * 100 + parseInt((m[2] || '0').padEnd(2, '0'), 10) : 0;
        };
        const recalc = () => {
            const used = Array.from(box.querySelectorAll('.amount-input')).reduce((s, i) => s + parse(i.value), 0);
            if (used === 0) { rest.textContent = ''; return; }
            const left = total - used;
            rest.textContent = left < 0 ? `${fmtNum.format(-left / 100)} € zu viel` : `Rest ${fmtNum.format(left / 100)} € bleibt bei der Zuordnung oben`;
            rest.classList.toggle('neg', left < 0);
        };
        box.addEventListener('input', recalc);
        add.hidden = false;
        add.addEventListener('click', () => {
            const rowsNow = box.querySelectorAll('.split-row');
            const clone = rowsNow[rowsNow.length - 1].cloneNode(true);
            const n = rowsNow.length;
            clone.querySelectorAll('[name]').forEach((el) => {
                el.name = el.name.replace(/splits\[\d+\]/, `splits[${n}]`);
                if (el.tagName === 'SELECT') { el.selectedIndex = 0; } else { el.value = ''; }
            });
            box.append(clone);
            clone.querySelector('select').focus();
        });
        recalc();
    };

    if (panel) {
        toggle.hidden = false;
        let stored = null;
        try { stored = localStorage.getItem('banking.detail'); } catch (e) { /* privat */ }
        setOpen(!narrow.matches && stored !== '0', false);
        toggle.addEventListener('click', () => setOpen(panel.hidden));
        panel.querySelector('[data-detail-close]').addEventListener('click', () => setOpen(false));
        panel.querySelector('[data-detail-prev]').addEventListener('click', () => show(Math.max(0, active - 1), true));
        panel.querySelector('[data-detail-next]').addEventListener('click', () => show(Math.min(rows.length - 1, active + 1), true));
        narrow.addEventListener('change', () => setOpen(!narrow.matches && !panel.hidden, false));
    }

    boxes.forEach((box, i) => {
        box.addEventListener('click', (e) => {
            if (e.shiftKey && last !== null) { setRange(last, i, box.checked); }
            last = i;
            update();
        });
        const row = rows[i];
        // Umschalt+Klick soll Zeilen auswählen, nicht Text markieren.
        row.addEventListener('mousedown', (e) => { if (e.shiftKey) { e.preventDefault(); } });
        row.addEventListener('click', (e) => {
            if (e.target === box || e.target.closest('.col-check')) {
                if (e.target !== box) { box.click(); }
                return;
            }
            const link = e.target.closest('a');
            if (link && (e.ctrlKey || e.metaKey)) {
                return; // Link in neuem Tab öffnen
            }
            if (e.shiftKey || e.ctrlKey || e.metaKey) {
                box.checked = !box.checked;
                if (e.shiftKey && last !== null) { setRange(last, i, box.checked); }
                last = i;
                update();
                if (link) { e.preventDefault(); }
                return;
            }
            if (!link && String(window.getSelection())) {
                return; // Text wird markiert
            }
            if (panel) {
                e.preventDefault();
                show(i);
            }
        });
    });
    all.addEventListener('change', () => { boxes.forEach((b) => { b.checked = all.checked; }); last = null; update(); });
    bar.querySelector('[data-sel-clear]').addEventListener('click', clear);
    document.addEventListener('keydown', (e) => {
        const typing = e.target.closest?.('input, select, textarea') && e.target.type !== 'checkbox';
        if (e.key === 'Escape') {
            if (!bar.hidden) { clear(); return; }
            if (panel && !panel.hidden && narrow.matches) { setOpen(false); }
            return;
        }
        if (typing || !panel || panel.hidden || e.altKey || e.ctrlKey || e.metaKey) {
            return;
        }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            show(active < 0 ? 0 : Math.max(0, Math.min(rows.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1))), true);
        }
    });
    update();
});

// Kategorie-Feld zum Tippen: filtert die Liste, legt bei Bedarf eine neue Kategorie an.
// Die eigentliche <select> bleibt im Formular und trägt den Wert.
const norm = (s) => s.toLocaleLowerCase('de').normalize('NFD').replace(/[̀-ͯ]/g, '');
const initCombos = (root) => {
    root.querySelectorAll('select[data-combo]:not([data-combo-ready])').forEach((sel) => {
        sel.dataset.comboReady = '1';
        sel.classList.add('sr-only');
        sel.tabIndex = -1;
        const box = document.createElement('div');
        box.className = 'combo';
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'input';
        input.autocomplete = 'off';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-label', 'Kategorie suchen oder neu anlegen');
        input.placeholder = 'Tippen zum Suchen …';
        const list = document.createElement('ul');
        list.className = 'combo-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        const create = document.createElement('div');
        create.className = 'combo-create';
        create.hidden = true;
        box.append(input, list, create);
        sel.after(box);

        const label = () => (sel.selectedOptions[0]?.value ? sel.selectedOptions[0].textContent.replace(' (allgemein)', '').trim() : '');
        input.value = label();
        let items = [];
        let cursor = -1;

        const choose = (opt) => {
            const changed = sel.value !== opt.value;
            sel.value = opt.value;
            sel.dispatchEvent(new Event('change', { bubbles: true }));
            input.value = label();
            close();
            // Schnell ändern: Kategorie sofort speichern
            if (sel.hasAttribute('data-autosave') && sel.form && (changed || opt.dataset.fresh)) {
                sel.form.requestSubmit();
            }
        };
        const close = () => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            cursor = -1;
        };
        const mark = () => items.forEach((li, i) => li.classList.toggle('is-active', i === cursor));
        const groups = () => Array.from(sel.querySelectorAll('optgroup')).map((g) => ({ label: g.label, id: g.querySelector('option')?.value }));

        const render = () => {
            const q = norm(input.value.trim());
            list.replaceChildren();
            items = [];
            const add = (text, cls, onPick) => {
                const li = document.createElement('li');
                li.textContent = text;
                li.className = cls;
                if (onPick) {
                    li.setAttribute('role', 'option');
                    li.addEventListener('mousedown', (e) => { e.preventDefault(); onPick(); });
                    items.push(li);
                }
                list.append(li);
            };
            const auto = sel.querySelector('option[value=""]');
            if (!q && auto) {
                add(auto.textContent, 'combo-opt combo-auto', () => choose(auto));
            }
            let exact = false;
            sel.querySelectorAll('optgroup').forEach((g) => {
                const groupHit = q && norm(g.label).includes(q);
                const opts = Array.from(g.querySelectorAll('option')).filter((o) => !q || groupHit || norm(o.textContent).includes(q));
                if (opts.length === 0) {
                    return;
                }
                add(g.label, 'combo-group');
                opts.forEach((o) => {
                    exact ||= norm(o.textContent.replace(' (allgemein)', '').trim()) === q;
                    add(o.textContent, 'combo-opt' + (o.value === sel.value ? ' is-selected' : ''), () => choose(o));
                });
            });
            if (q && !exact && sel.dataset.createUrl) {
                add('+ „' + input.value.trim() + '“ als neue Kategorie anlegen …', 'combo-opt combo-new', () => openCreate(input.value.trim()));
            }
            cursor = items.length > 0 && q ? 0 : -1;
            mark();
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };

        const openCreate = (name) => {
            close();
            create.replaceChildren();
            const text = document.createElement('span');
            text.textContent = 'Neue Kategorie „' + name + '“ unter:';
            const parent = document.createElement('select');
            parent.className = 'input';
            parent.setAttribute('aria-label', 'Obergruppe');
            const none = new Option('– eigene Obergruppe –', '');
            parent.append(none);
            groups().forEach((g) => parent.append(new Option(g.label, g.id)));
            const ok = document.createElement('button');
            ok.type = 'button';
            ok.className = 'btn btn-primary btn-small';
            ok.textContent = 'Anlegen';
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'btn btn-small';
            cancel.textContent = 'Abbrechen';
            const msg = document.createElement('span');
            msg.className = 'form-msg is-error';
            cancel.addEventListener('click', () => { create.hidden = true; input.value = label(); });
            ok.addEventListener('click', async () => {
                ok.disabled = true;
                const body = new FormData();
                body.append('_csrf_token', sel.dataset.createToken);
                body.append('name', name);
                body.append('parent', parent.value);
                try {
                    const res = await fetch(sel.dataset.createUrl, { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    const data = await res.json();
                    if (!res.ok) {
                        throw new Error(data.error || 'Fehler');
                    }
                    const opt = new Option(data.name, String(data.id));
                    let group = data.parent ? sel.querySelector('option[value="' + data.parent + '"]')?.parentElement : null;
                    if (!group) {
                        group = document.createElement('optgroup');
                        group.label = data.name;
                        sel.append(group);
                    }
                    opt.dataset.fresh = '1';
                    group.append(opt);
                    create.hidden = true;
                    choose(opt);
                } catch (e) {
                    msg.textContent = e.message || 'Anlegen fehlgeschlagen.';
                    ok.disabled = false;
                }
            });
            create.append(text, parent, ok, cancel, msg);
            create.hidden = false;
            parent.focus();
        };

        input.addEventListener('focus', () => { input.select(); render(); });
        input.addEventListener('input', render);
        input.addEventListener('blur', () => { close(); if (create.hidden) { input.value = label(); } });
        input.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (list.hidden) { render(); }
                cursor = Math.max(0, Math.min(items.length - 1, cursor + (e.key === 'ArrowDown' ? 1 : -1)));
                mark();
                items[cursor]?.scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                if (!list.hidden && cursor >= 0) {
                    e.preventDefault();
                    items[cursor].dispatchEvent(new MouseEvent('mousedown'));
                }
            } else if (e.key === 'Escape') {
                close();
                input.value = label();
            }
        });
    });
};
document.addEventListener('DOMContentLoaded', () => initCombos(document));
window.initCombos = initCombos;

// Zurück: zur vorigen Seite der App, sonst zur Übersicht (Link-Ziel).
document.addEventListener('DOMContentLoaded', () => {
    const back = document.querySelector('[data-back]');
    if (!back) {
        return;
    }
    let sameOrigin = false;
    try {
        sameOrigin = document.referrer !== '' && new URL(document.referrer).origin === location.origin && document.referrer !== location.href;
    } catch (e) {
        sameOrigin = false;
    }
    if (sameOrigin && history.length > 1) {
        back.addEventListener('click', (e) => { e.preventDefault(); history.back(); });
    }
});

// Auf-/Zugeklappt merken (z. B. Verlauf in den Umsätzen)
const initRemember = (root) => {
    root.querySelectorAll('details[data-remember]').forEach((d) => {
        const key = 'open:' + d.dataset.remember;
        try {
            const saved = localStorage.getItem(key);
            if (saved !== null) { d.open = saved === '1'; }
            d.addEventListener('toggle', () => localStorage.setItem(key, d.open ? '1' : '0'));
        } catch (e) { /* ohne Speicher einfach offen */ }
    });
};
document.addEventListener('DOMContentLoaded', () => initRemember(document));

// Verlauf: Kontostand, Zu-/Abgänge oder beides; die Wahl bleibt gespeichert
const initFlowSwitch = (root) => {
    const body = root.querySelector('[data-flow-view]');
    const group = body?.querySelector('[data-flow-switch]');
    if (!group) {
        return;
    }
    const buttons = Array.from(group.querySelectorAll('button'));
    const show = (view) => {
        body.dataset.view = view;
        buttons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.show === view)));
    };
    try {
        const saved = localStorage.getItem('verlauf-ansicht');
        if (buttons.some((b) => b.dataset.show === saved)) { show(saved); }
    } catch (e) { /* ohne Speicher gilt die Voreinstellung */ }
    group.hidden = false;
    buttons.forEach((b) => b.addEventListener('click', () => {
        show(b.dataset.show);
        try { localStorage.setItem('verlauf-ansicht', b.dataset.show); } catch (e) { /* egal */ }
    }));
};
document.addEventListener('DOMContentLoaded', () => initFlowSwitch(document));

// Diagramme: Werte sofort neben dem Mauszeiger statt als träger Browser-Hinweis
const initChartTips = (root) => {
    const slots = root.querySelectorAll('[data-tip]');
    if (slots.length === 0) {
        return;
    }
    let tip = document.querySelector('.chart-tip');
    if (!tip) {
        tip = document.createElement('div');
        tip.className = 'chart-tip';
        document.body.append(tip);
    }
    tip.hidden = true;
    const place = (x, y) => {
        tip.style.left = Math.max(8, Math.min(x + 14, window.innerWidth - tip.offsetWidth - 8)) + 'px';
        tip.style.top = Math.max(8, y - tip.offsetHeight - 12) + 'px';
    };
    slots.forEach((slot) => {
        slot.querySelector('title')?.remove();
        slot.setAttribute('aria-label', slot.dataset.tip.replaceAll('\n', ', '));
        const open = () => { tip.textContent = slot.dataset.tip; tip.hidden = false; };
        const close = () => { tip.hidden = true; };
        slot.addEventListener('pointermove', (e) => { open(); place(e.clientX, e.clientY); });
        slot.addEventListener('pointerleave', close);
        slot.addEventListener('focus', () => { if (slot.matches(':focus-visible')) { const r = slot.getBoundingClientRect(); open(); place(r.left, r.top + r.height / 2); } });
        slot.addEventListener('blur', close);
    });
};
document.addEventListener('DOMContentLoaded', () => initChartTips(document));

// Verlauf: Mausrad zoomt um den Tag unter dem Mauszeiger. Das Diagramm folgt sofort,
// die Liste (ganze Seite) zieht nach, sobald das Rad kurz ruht. "Zurück" im Browser nimmt den Zoom zurück.
document.addEventListener('DOMContentLoaded', () => {
    const DAY = 86400000;
    const MIN_DAYS = 7;
    const SCROLL_KEY = 'verlauf-scroll';
    try {
        const y = sessionStorage.getItem(SCROLL_KEY);
        if (y !== null) {
            sessionStorage.removeItem(SCROLL_KEY);
            window.scrollTo(0, Number(y));
        }
    } catch (e) { /* ohne Speicher oben beginnen */ }

    const toDay = (s) => Date.parse(s + 'T00:00:00Z') / DAY;
    const toIso = (d) => new Date(d * DAY).toISOString().slice(0, 10);
    let range = null; // [von, bis) in Tagen, mit Nachkommastellen, damit kleine Schritte nicht verloren gehen
    let limits = null;
    let wanted = null;
    let loading = false;
    let failed = false;
    let timer;
    let lastZoom = -Infinity;

    const urlFor = () => {
        const url = new URL(location.href);
        ['zeitraum', 'von', 'bis', 'seite'].forEach((k) => url.searchParams.delete(k));
        const from = Math.round(range[0]);
        const to = Math.max(from, Math.round(range[1]) - 1);
        if (from > limits[0] || to < limits[1] - 1) {
            url.searchParams.set('zeitraum', 'frei');
            url.searchParams.set('von', toIso(from));
            url.searchParams.set('bis', toIso(to));
        }
        return url.href;
    };
    const load = async () => {
        if (loading) {
            return; // danach wird der neueste Stand geholt
        }
        loading = true;
        try {
            for (let url = null; url !== wanted;) {
                url = wanted;
                const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Banking-Request': 'flow' } });
                if (!res.ok || res.redirected) {
                    throw new Error('Verlauf nicht geladen');
                }
                const box = document.createElement('div');
                box.innerHTML = await res.text();
                const card = box.querySelector('.flow-card');
                const old = document.querySelector('.flow-card');
                if (card && old) {
                    initRemember(box);
                    initFlowSwitch(box);
                    old.replaceWith(card);
                    initChartTips(card);
                }
            }
        } catch (e) {
            failed = true; // z. B. abgemeldet: die ganze Seite laden klärt es
        }
        loading = false;
    };
    const settle = () => {
        if (loading && !failed) {
            timer = setTimeout(settle, 100);
            return;
        }
        if (wanted === location.href) {
            return;
        }
        try { sessionStorage.setItem(SCROLL_KEY, String(window.scrollY)); } catch (e) { /* egal */ }
        location.assign(wanted);
    };

    document.addEventListener('wheel', (e) => {
        const svg = e.target instanceof Element ? e.target.closest('[data-flow-zoom] svg') : null;
        // Strg+Rad bleibt der Zoom des Browsers, seitliches Wischen bleibt Scrollen
        if (!svg || e.ctrlKey || e.deltaY === 0 || Math.abs(e.deltaX) > Math.abs(e.deltaY)) {
            return;
        }
        const data = svg.closest('[data-flow-zoom]').dataset;
        if (!range) {
            range = [toDay(data.from), toDay(data.to) + 1];
            limits = [toDay(data.min), toDay(data.max) + 1];
        }
        const length = range[1] - range[0];
        const full = limits[1] - limits[0];
        const delta = Math.max(-480, Math.min(480, e.deltaY * (e.deltaMode === 1 ? 33 : 1)));
        // Ganz herausgezoomt scrollt das Rad wieder die Seite
        if (delta > 0 && length >= full) {
            // ... aber erst nach kurzer Pause, damit die Seite beim Herauszoomen nicht wegspringt
            if (e.timeStamp - lastZoom < 400) {
                e.preventDefault();
                lastZoom = e.timeStamp;
            }
            return;
        }
        e.preventDefault();
        lastZoom = e.timeStamp;
        const next = Math.min(full, Math.max(Math.min(MIN_DAYS, length), length * Math.exp(delta * 0.0025)));
        const box = svg.getBoundingClientRect();
        const [left, right] = [Number(svg.dataset.plotLeft), Number(svg.dataset.plotRight)];
        const at = Math.max(0, Math.min(1, ((e.clientX - box.left) / box.width - left) / (right - left)));
        const from = Math.max(limits[0], Math.min(limits[1] - next, range[0] + at * (length - next)));
        range = [from, from + next];
        wanted = urlFor();
        load();
        clearTimeout(timer);
        timer = setTimeout(settle, 700);
    }, { passive: false });

    // Aus dem Browser-Verlauf wiederhergestellt: der Zoom gehört zur alten Ansicht
    window.addEventListener('pageshow', (e) => { if (e.persisted) { location.reload(); } });
});

// Offener Tab ohne Aktivität: nach 60 Minuten neu laden, der Server meldet dann ab und zeigt die Anmeldung.
(() => {
    if (!document.documentElement.hasAttribute('data-idle-logout')) {
        return;
    }
    const limit = 60 * 60 * 1000 + 5000;
    let timer;
    const reset = () => { clearTimeout(timer); timer = setTimeout(() => window.location.reload(), limit); };
    const origFetch = window.fetch.bind(window);
    window.fetch = (...args) => { reset(); return origFetch(...args); };
    reset();
})();

// Handy: den aktiven Menüpunkt in der wischbaren Leiste unten sichtbar machen
document.addEventListener('DOMContentLoaded', () => {
    const nav = document.querySelector('.nav');
    const active = nav?.querySelector('a.active');
    if (active && nav.scrollWidth > nav.clientWidth) {
        nav.scrollLeft = active.offsetLeft - nav.offsetLeft - (nav.clientWidth - active.offsetWidth) / 2;
    }
});

// Löschen nur nach Rückfrage (Formulare mit data-confirm)
document.addEventListener('submit', (e) => {
    const f = e.target;
    if (f instanceof HTMLFormElement && f.dataset.confirm && !window.confirm(f.dataset.confirm)) {
        e.preventDefault();
        e.stopImmediatePropagation();
    }
}, true);
