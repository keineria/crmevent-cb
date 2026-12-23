// Keeps the guide's sheet available without signal. Only pages under /guia/ are saved, and only on this phone.
const CACHE = 'guia-v1';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);
    if (event.request.method !== 'GET' || url.origin !== self.location.origin || !/^\/guia\/[A-Za-z0-9]{40}$/.test(url.pathname)) return;

    event.respondWith(
        (async () => {
            const cache = await caches.open(CACHE);
            const abort = new AbortController();
            // In the field a phone often shows signal that carries nothing: don't leave the guide waiting.
            const timer = setTimeout(() => abort.abort(), 8000);
            try {
                const response = await fetch(url.pathname, { signal: abort.signal, credentials: 'same-origin', cache: 'no-store' });
                if (response.ok) await cache.put(url.pathname, response.clone());
                else if (response.status === 404 || response.status === 410) await cache.delete(url.pathname);
                else throw new Error('server');
                return response;
            } catch (error) {
                const saved = await cache.match(url.pathname);
                return saved || new Response('<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><p style="font:18px sans-serif;padding:24px">Sin conexión. Abre este enlace una vez con internet para guardar la lista en el celular.</p>', { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            } finally {
                clearTimeout(timer);
            }
        })(),
    );
});
