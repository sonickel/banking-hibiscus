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
