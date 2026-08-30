// Service Worker - PWA Inventario
//
// Stesse strategie del Service Worker di VENDITE (cache-first sugli asset
// precaricati, network-only su /api/, fallback offline.html), con una cache
// dal nome diverso e la lista di precarico di questa app.
//
// Le due PWA vivono su due domini distinti: scope, cache e installazione sono
// separati per costruzione, non c'è modo che si pestino i piedi. Il nome
// diverso della cache serve solo a rendere leggibile ciò che si vede negli
// strumenti di sviluppo.
//
// Aggiornamento: incrementare CACHE_VERSION ad ogni release per invalidare
// la cache precedente. skipWaiting + clients.claim attivano subito la nuova
// versione; l'utente viene notificato lato pagina (vedi js/pwa.js).

const CACHE_VERSION = 'v2';
const STATIC_CACHE = `inventario-static-${CACHE_VERSION}`;
const OFFLINE_URL = '/offline.html';

const PRECACHE_ASSETS = [
  '/',
  '/index.html',
  '/offline.html',
  '/manifest.json',
  '/css/style.css',
  '/css/inventario.css',
  '/js/app.js',
  '/js/auth.js',
  '/js/inventario.js',
  '/js/scanner.js',
  '/js/pwa.js',
  '/js/vendor/html5-qrcode.min.js',
  '/icons/icon-192.png',
  '/icons/icon-512.png',
  '/icons/icon-maskable-192.png',
  '/icons/icon-maskable-512.png',
  '/icons/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(STATIC_CACHE).then((cache) =>
      // cache: 'reload' salta la cache HTTP del browser. Senza, il precarico
      // può prendere da lì una copia vecchia di un asset e congelarla nella
      // cache nuova: il Service Worker la servirebbe poi a ogni avvio, e una
      // index.html disallineata dal JS lascerebbe l'app vuota in modo
      // permanente, non solo fino al ricaricamento successivo.
      cache.addAll(PRECACHE_ASSETS.map((url) => new Request(url, { cache: 'reload' })))
    )
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      const cacheNames = await caches.keys();
      await Promise.all(
        cacheNames
          .filter((name) => name !== STATIC_CACHE)
          .map((name) => caches.delete(name))
      );
      await self.clients.claim();
    })()
  );
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('fetch', (event) => {
  const { request } = event;

  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);

  // Network-only su /api/: comprende anche il download di un file di
  // inventario, che non deve MAI arrivare da una copia in cache — sarebbe il
  // conteggio com'era a una scansione qualsiasi del passato.
  if (url.pathname.startsWith('/api/')) {
    event.respondWith(fetch(request));
    return;
  }

  event.respondWith(
    (async () => {
      const cached = await caches.match(request);
      if (cached) {
        return cached;
      }

      try {
        const response = await fetch(request);
        if (response.ok) {
          const cache = await caches.open(STATIC_CACHE);
          cache.put(request, response.clone());
        }
        return response;
      } catch (error) {
        if (request.mode === 'navigate') {
          const offline = await caches.match(OFFLINE_URL);
          if (offline) {
            return offline;
          }
        }
        throw error;
      }
    })()
  );
});
