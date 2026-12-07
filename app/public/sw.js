// Service Worker der Banking-App.
// Absichtlich minimal: Es werden NUR Design-Dateien (/assets, /icons) und die Offline-Seite
// gespeichert. Seiten mit Bankdaten landen nie im Cache des Geräts.
const CACHE = 'banking-static-v1';
const OFFLINE_URL = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((c) => c.addAll([OFFLINE_URL, '/offline.css', '/icons/icon.svg'])));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return;
    }
    const url = new URL(req.url);
    if (url.origin !== self.location.origin || url.pathname.startsWith('/vnc/')) {
        return;
    }
    if (req.mode === 'navigate') {
        // Seiten immer frisch vom Server; nur bei fehlender Verbindung die Offline-Seite.
        event.respondWith(fetch(req).catch(() => caches.match(OFFLINE_URL)));
        return;
    }
    if (url.pathname.startsWith('/assets/') || url.pathname.startsWith('/icons/')) {
        event.respondWith(
            caches.match(req).then((hit) => hit || fetch(req).then((res) => {
                if (res.ok) {
                    const copy = res.clone();
                    caches.open(CACHE).then((c) => c.put(req, copy));
                }
                return res;
            })),
        );
    }
});
