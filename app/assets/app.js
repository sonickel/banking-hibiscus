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
        setTimeout(poll, initial === 'switching' ? 1500 : 5000);
    };
    setTimeout(poll, initial === 'switching' ? 1500 : 5000);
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
            body.innerHTML = html; // vom Server mit Twig-Escaping erzeugt, gleiche Herkunft
            body.scrollTop = 0;
        }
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
