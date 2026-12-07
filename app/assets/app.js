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

// Umsätze: mehrere Zeilen auswählen (Klick, Umschalt+Klick für Bereiche) und unten die Summe zeigen.
document.addEventListener('DOMContentLoaded', () => {
    const table = document.querySelector('[data-select-table]');
    const bar = document.querySelector('[data-selection-bar]');
    if (!table || !bar) {
        return;
    }
    const fmt = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' });
    const boxes = Array.from(table.querySelectorAll('tbody input[data-select]'));
    const all = table.querySelector('[data-select-all]');
    let last = null;

    const update = () => {
        let sum = 0; let inc = 0; let out = 0; let n = 0;
        boxes.forEach((b) => {
            const row = b.closest('tr');
            row.classList.toggle('is-selected', b.checked);
            if (!b.checked) {
                return;
            }
            const cents = parseInt(row.dataset.amount, 10) || 0;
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

    boxes.forEach((box, i) => {
        box.addEventListener('click', (e) => {
            if (e.shiftKey && last !== null) { setRange(last, i, box.checked); }
            last = i;
            update();
        });
        // Klick irgendwo in die Zeile wählt sie aus (außer beim Markieren von Text).
        const row = box.closest('tr');
        // Umschalt+Klick soll Zeilen auswählen, nicht Text markieren.
        row.addEventListener('mousedown', (e) => { if (e.shiftKey) { e.preventDefault(); } });
        row.addEventListener('click', (e) => {
            if (e.target === box || e.target.closest('a') || (!e.shiftKey && String(window.getSelection()))) {
                return;
            }
            box.checked = !box.checked;
            if (e.shiftKey && last !== null) { setRange(last, i, box.checked); }
            last = i;
            update();
        });
    });
    all.addEventListener('change', () => { boxes.forEach((b) => { b.checked = all.checked; }); last = null; update(); });
    bar.querySelector('[data-sel-clear]').addEventListener('click', () => { boxes.forEach((b) => { b.checked = false; }); last = null; update(); });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !bar.hidden) { boxes.forEach((b) => { b.checked = false; }); update(); }
    });
    update();
});
