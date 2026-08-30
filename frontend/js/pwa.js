// Registrazione Service Worker, notifica di aggiornamento e logica di
// installabilità (beforeinstallprompt).

const SW_URL = '/sw.js';

let deferredInstallPrompt = null;

export function registerServiceWorker() {
  if (!('serviceWorker' in navigator)) {
    return;
  }

  window.addEventListener('load', async () => {
    try {
      const registration = await navigator.serviceWorker.register(SW_URL);

      // Chrome limita il controllo automatico di aggiornamento del SW a una
      // volta ogni 24h, indipendentemente dagli header Cache-Control. Forziamo
      // un check esplicito ad ogni apertura/ripresa dell'app per propagare le
      // release senza dover attendere il throttle del browser.
      registration.update();
      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
          registration.update();
        }
      });

      registration.addEventListener('updatefound', () => {
        const installingWorker = registration.installing;
        if (!installingWorker) {
          return;
        }

        installingWorker.addEventListener('statechange', () => {
          const hasActiveController = Boolean(navigator.serviceWorker.controller);
          if (installingWorker.state === 'installed' && hasActiveController) {
            document.dispatchEvent(
              new CustomEvent('sw-update-available', { detail: { registration } })
            );
          }
        });
      });
    } catch (error) {
      console.error('Registrazione Service Worker fallita.', error);
    }
  });

  let refreshing = false;
  navigator.serviceWorker.addEventListener('controllerchange', () => {
    if (refreshing) {
      return;
    }
    refreshing = true;
    window.location.reload();
  });
}

/**
 * @param {HTMLElement} banner
 * @param {HTMLButtonElement} updateButton
 */
export function setupUpdateNotification(banner, updateButton) {
  document.addEventListener('sw-update-available', (event) => {
    const { registration } = event.detail;
    banner.hidden = false;

    updateButton.addEventListener(
      'click',
      () => {
        if (registration.waiting) {
          registration.waiting.postMessage({ type: 'SKIP_WAITING' });
        }
        banner.hidden = true;
      },
      { once: true }
    );
  });
}

/**
 * @param {HTMLElement} banner
 * @param {HTMLButtonElement} installButton
 * @param {HTMLButtonElement} dismissButton
 */
export function setupInstallPrompt(banner, installButton, dismissButton) {
  window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    deferredInstallPrompt = event;
    banner.hidden = false;
  });

  installButton.addEventListener('click', async () => {
    banner.hidden = true;
    if (!deferredInstallPrompt) {
      return;
    }
    deferredInstallPrompt.prompt();
    await deferredInstallPrompt.userChoice;
    deferredInstallPrompt = null;
  });

  dismissButton.addEventListener('click', () => {
    banner.hidden = true;
  });

  window.addEventListener('appinstalled', () => {
    banner.hidden = true;
    deferredInstallPrompt = null;
  });
}
