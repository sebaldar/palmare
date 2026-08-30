// Service Worker - PWA Scheda Articolo
//
// Strategie:
// - cache-first per gli asset statici precaricati (shell, CSS, JS, libreria
//   scanner, icone, manifest);
// - network-only per /api/: le risposte non vengono mai cachate;
// - fallback offline.html per la navigazione quando la rete è assente.
//
// Aggiornamento: incrementare CACHE_VERSION ad ogni release per invalidare
// la cache precedente. skipWaiting + clients.claim attivano subito la nuova
// versione; l'utente viene notificato lato pagina (vedi js/pwa.js).

const CACHE_VERSION = 'v15';
const STATIC_CACHE = `prodotto-static-${CACHE_VERSION}`;
const OFFLINE_URL = '/offline.html';

const PRECACHE_ASSETS = [
  '/',
  '/index.html',
  '/offline.html',
  '/manifest.json',
  '/css/style.css',
  '/css/prodotto.css',
  '/js/app.js',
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
      // cache nuova: il Service Worker la servirebbe poi a ogni avvio, e
      // l'aggiornamento non arriverebbe mai al dispositivo.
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

  // Network-only su /api/ e sulla pagina di diagnostica: quest'ultima è uno
  // strumento temporaneo, da modificare e ricaricare più volte di seguito, e
  // servirne una copia vecchia mentre si indaga un problema significa
  // misurare il codice sbagliato.
  if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/diagnostica')) {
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
