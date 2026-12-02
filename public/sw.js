/*
 * Zaylotix Jewellery ERP — service-worker KILL SWITCH.
 *
 * The product this codebase came from registered a service worker that cached pages and the whole /build bundle
 * forever so a POS could "work offline". This product does not implement offline operation yet, and a cache-first
 * bundle strands users on old code after a deploy. The application no longer registers any service worker.
 *
 * This file stays at /sw.js ONLY so that browsers which still hold the old worker fetch it on their next update
 * check, install it, and let it remove everything: it deletes every cache, unregisters itself and reloads open
 * tabs so they load fresh code from the network.
 */
self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        try {
            const keys = await caches.keys();
            await Promise.all(keys.map((key) => caches.delete(key)));
        } catch (e) { /* nothing to clear */ }

        await self.registration.unregister();

        const clients = await self.clients.matchAll({ type: 'window' });
        clients.forEach((client) => client.navigate(client.url));
    })());
});
