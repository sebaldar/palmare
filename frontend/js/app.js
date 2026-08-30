import { classifyDecodedText, getTorchFeature, getZoomFeature, startScanner, stopScanner } from './scanner.js';
import { registerServiceWorker, setupInstallPrompt, setupUpdateNotification } from './pwa.js';
import { login, logout, me } from './auth.js';

const READER_ELEMENT_ID = 'reader';
const EAN_PATTERN = /^(\d{8}|\d{12}|\d{13})$/;

/**
 * Forma canonica del codice a barre: un UPC-A a 12 cifre diventa l'EAN-13
 * corrispondente, che è lo stesso codice con uno zero davanti (vedi
 * classifyDecodedText in scanner.js e EanNormalizer lato server).
 *
 * @returns {string | null} null se non è un codice utilizzabile
 */
function normalizeEan(value) {
  const trimmed = value.trim();
  if (!EAN_PATTERN.test(trimmed)) {
    return null;
  }

  return trimmed.length === 12 ? `0${trimmed}` : trimmed;
}
// Stesso tetto di QuantitaNormalizer::MAX lato server: qui è comodità, il
// controllo che conta è quello dell'API.
const QUANTITA_MIN = 1;
const QUANTITA_MAX = 99;

const loginView = document.getElementById('login-view');
const scannerView = document.getElementById('scanner-view');
const resultView = document.getElementById('result-view');
const resultContent = document.getElementById('result-content');
const btnRescan = document.getElementById('btn-rescan');
const btnLogout = document.getElementById('btn-logout');
const loginForm = document.getElementById('login-form');
const loginError = document.getElementById('login-error');
const cameraControls = document.getElementById('camera-controls');
const zoomControl = document.getElementById('zoom-control');
const zoomRange = document.getElementById('zoom-range');
const zoomHint = document.getElementById('zoom-hint');
const btnTorch = document.getElementById('btn-torch');
const quantitaInput = document.getElementById('quantita');
const btnQuantitaMeno = document.getElementById('btn-quantita-meno');
const btnQuantitaPiu = document.getElementById('btn-quantita-piu');

let torchOn = false;
let scanning = false;
// Quando true, il prossimo codice decodificato viene interpretato come EAN
// da inserire nel form "Inserisci EAN" invece di avviare una vendita.
let eanCaptureMode = false;
// Prodotto (fornitore/merce) in attesa di correzione EAN, impostato quando
// l'API risponde action:"ean_required".
let pendingEanFix = null;

// Il controllo quantità è l'unica parte della pagina più recente del primo
// rilascio: su un dispositivo che ha in cache una index.html precedente questi
// nodi non esistono. Toccarli senza controllare interromperebbe il modulo qui,
// prima che una qualsiasi schermata venga mostrata, lasciando l'app vuota
// sotto l'header. Meglio degradare a un pezzo per scansione.
const quantitaDisponibile = Boolean(quantitaInput && btnQuantitaMeno && btnQuantitaPiu);

/**
 * Quantità impostata per la prossima scansione. Il campo è modificabile a
 * mano, quindi il valore va riletto e ricondotto nell'intervallo a ogni uso:
 * un input vuoto o "abc" vale 1 pezzo, non zero.
 */
function readQuantita() {
  if (!quantitaDisponibile) {
    return QUANTITA_MIN;
  }

  const value = Number.parseInt(quantitaInput.value, 10);
  if (!Number.isFinite(value)) {
    return QUANTITA_MIN;
  }

  return Math.min(Math.max(value, QUANTITA_MIN), QUANTITA_MAX);
}

function setQuantita(value) {
  if (!quantitaDisponibile) {
    return;
  }

  quantitaInput.value = String(Math.min(Math.max(value, QUANTITA_MIN), QUANTITA_MAX));
}

function clearChildren(element) {
  while (element.firstChild) {
    element.removeChild(element.firstChild);
  }
}

function showView(view) {
  loginView.hidden = view !== 'login';
  scannerView.hidden = view !== 'scanner';
  resultView.hidden = view !== 'result';
  btnLogout.hidden = view === 'login';
}

function renderMessage(className, text) {
  clearChildren(resultContent);
  const p = document.createElement('p');
  p.className = className;
  p.textContent = text;
  resultContent.appendChild(p);
}

function renderUnrecognized(rawText) {
  clearChildren(resultContent);

  const message = document.createElement('p');
  message.className = 'error-message';
  message.textContent = 'Codice non riconosciuto';
  resultContent.appendChild(message);

  const raw = document.createElement('p');
  raw.className = 'raw-code';
  raw.textContent = rawText;
  resultContent.appendChild(raw);
}

function appendProductInfo(card, product) {
  const codiceRow = document.createElement('p');
  codiceRow.className = 'product-codice-row';
  codiceRow.textContent = `Cod. ${product.fornitore} / ${product.merce}`;
  card.appendChild(codiceRow);

  const descr = document.createElement('p');
  descr.className = 'product-descr';
  descr.textContent = product.descrizione;
  card.appendChild(descr);

  const prezzo = document.createElement('p');
  prezzo.className = 'product-prezzo';
  prezzo.textContent = `${product.prezzo_unitario} €`;
  card.appendChild(prezzo);
}

function renderSaleRegistered(product, vendita) {
  clearChildren(resultContent);

  const card = document.createElement('div');
  card.className = 'product-card sale-registered';
  appendProductInfo(card, product);

  const ean = document.createElement('p');
  ean.className = 'product-ean';
  ean.textContent = `EAN: ${product.codice_ean ?? 'n/d'}`;
  card.appendChild(ean);

  const giacenza = document.createElement('p');
  giacenza.className = 'product-quantita';
  giacenza.textContent = `Giacenza: ${vendita.esistente ?? 'n/d'}`;
  card.appendChild(giacenza);

  // Con più pezzi in una sola scansione il totale del giorno da solo non
  // basta a capire cosa è appena stato scritto.
  if (vendita.quantita > 1) {
    const registrati = document.createElement('p');
    registrati.className = 'vendita-registrati';
    registrati.textContent = `Registrati ora: ${vendita.quantita} pezzi`;
    card.appendChild(registrati);
  }

  const esito = document.createElement('p');
  esito.className = 'vendita-esito';
  esito.textContent = `Venduto oggi: ${vendita.numero_oggi} pezzi`;
  card.appendChild(esito);

  // La vendita è comunque registrata: qui si segnala solo che l'articolo
  // risultava già a zero (o in negativo) in inventario, quindi la giacenza
  // del gestionale non è stata scalata ed è da correggere.
  if (vendita.giacenza_esaurita) {
    const avviso = document.createElement('p');
    avviso.className = 'warning-message giacenza-warning';
    avviso.textContent =
      'Giacenza insufficiente in inventario: vendita registrata comunque. Da correggere nel gestionale.';
    card.appendChild(avviso);
  }

  resultContent.appendChild(card);
}

function renderEanRequired(product, quantita, prefill) {
  // Il prodotto completo viene conservato: la schermata di conferma va
  // ripresentata con descrizione e prezzo dopo la scansione dell'EAN, perché
  // qui l'operatore sta autorizzando una modifica permanente all'anagrafica
  // del gestionale e deve vedere su quale articolo la sta facendo. Con la
  // quantità vale lo stesso: la vendita viene registrata solo dopo la
  // conferma dell'EAN, e nel frattempo il campo nella schermata scanner
  // potrebbe essere cambiato.
  pendingEanFix = { fornitore: product.fornitore, merce: product.merce, product, quantita };

  clearChildren(resultContent);

  const card = document.createElement('div');
  card.className = 'product-card';
  appendProductInfo(card, product);

  const warning = document.createElement('p');
  warning.className = 'warning-message';
  warning.textContent = 'EAN mancante o non valido per questo prodotto: inseriscilo per registrare la vendita.';
  card.appendChild(warning);

  if (quantita > 1) {
    const pezzi = document.createElement('p');
    pezzi.className = 'product-quantita';
    pezzi.textContent = `Da registrare: ${quantita} pezzi`;
    card.appendChild(pezzi);
  }

  const form = document.createElement('div');
  form.className = 'ean-fix-form';

  const input = document.createElement('input');
  input.type = 'text';
  input.inputMode = 'numeric';
  input.placeholder = 'Codice EAN (8, 12 o 13 cifre)';
  input.value = prefill ?? '';
  form.appendChild(input);

  const actions = document.createElement('div');
  actions.className = 'ean-fix-actions';

  const btnScan = document.createElement('button');
  btnScan.type = 'button';
  btnScan.className = 'btn btn-secondary';
  btnScan.textContent = 'Scansiona EAN';
  btnScan.addEventListener('click', () => {
    eanCaptureMode = true;
    scanning = true;
    showView('scanner');
    startScanner(READER_ELEMENT_ID, handleDecoded).catch(() => {
      scanning = false;
      eanCaptureMode = false;
      showView('result');
      renderEanRequired(product, quantita, input.value);
      renderMessage('error-message', 'Impossibile accedere alla fotocamera.');
    });
  });
  actions.appendChild(btnScan);

  const btnConfirm = document.createElement('button');
  btnConfirm.type = 'button';
  btnConfirm.className = 'btn btn-primary';
  btnConfirm.textContent = 'Conferma';
  btnConfirm.addEventListener('click', () => {
    const ean = normalizeEan(input.value);
    if (ean === null) {
      input.focus();
      return;
    }
    confirmEanFix(ean);
  });
  actions.appendChild(btnConfirm);

  form.appendChild(actions);
  card.appendChild(form);

  resultContent.appendChild(card);
}

/**
 * Identifica il *tentativo di scrittura*, non la singola richiesta HTTP: se
 * la risposta si perde e l'operatore riprova, la chiave resta la stessa e il
 * backend restituisce l'esito originale invece di registrare una seconda
 * vendita. getRandomValues (a differenza di randomUUID) è disponibile anche
 * fuori da un contesto sicuro, es. in test su http://10.10.0.4:8182.
 */
function newIdempotencyKey() {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

async function apiPost(url, payload) {
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await response.json();
  return { status: response.status, data };
}

function handleApiResult(status, data, quantita) {
  if (status === 401) {
    showLoginView();
    return;
  }

  if (!data.success) {
    renderMessage('error-message', data.message || 'Errore.');
    return;
  }

  if (data.action === 'ean_required') {
    renderEanRequired(data.product, quantita);
    return;
  }

  pendingEanFix = null;
  renderSaleRegistered(data.product, data.vendita);
}

/**
 * Invia una scrittura e, se la rete cade, offre un "Riprova" che rispedisce
 * *esattamente* la stessa richiesta — stessa chiave di idempotenza compresa.
 * È il punto in cui la protezione contro le doppie registrazioni diventa
 * reale: riscansionare il prodotto genererebbe invece una chiave nuova.
 */
async function sendWrite(url, payload) {
  renderMessage('status-message', 'Registrazione in corso...');

  try {
    const { status, data } = await apiPost(url, payload);
    handleApiResult(status, data, payload.quantita);
  } catch {
    renderNetworkRetry(url, payload);
  }
}

function renderNetworkRetry(url, payload) {
  clearChildren(resultContent);

  const message = document.createElement('p');
  message.className = 'error-message';
  message.textContent = 'Errore di rete: non è stato possibile confermare la registrazione.';
  resultContent.appendChild(message);

  const hint = document.createElement('p');
  hint.className = 'hint';
  hint.textContent = 'Tocca "Riprova": la vendita non verrà registrata due volte.';
  resultContent.appendChild(hint);

  const retry = document.createElement('button');
  retry.type = 'button';
  retry.className = 'btn btn-primary';
  retry.textContent = 'Riprova';
  retry.addEventListener('click', () => sendWrite(url, payload));
  resultContent.appendChild(retry);
}

async function registerSale(payload) {
  showView('result');

  await sendWrite('/api/vendita', { ...payload, idempotency_key: newIdempotencyKey() });
}

async function confirmEanFix(ean) {
  if (!pendingEanFix) {
    return;
  }

  await sendWrite('/api/vendita/ean', {
    fornitore: pendingEanFix.fornitore,
    merce: pendingEanFix.merce,
    ean,
    quantita: pendingEanFix.quantita,
    idempotency_key: newIdempotencyKey(),
  });
}

async function handleDecoded(decodedText) {
  if (!scanning) {
    return;
  }
  scanning = false;
  await stopScanner();

  if (eanCaptureMode) {
    eanCaptureMode = false;
    const trimmed = decodedText.trim();
    showView('result');
    if (pendingEanFix) {
      renderEanRequired(
        pendingEanFix.product,
        pendingEanFix.quantita,
        normalizeEan(trimmed) ?? ''
      );
    }
    return;
  }

  const classified = classifyDecodedText(decodedText);

  if (!classified) {
    showView('result');
    renderUnrecognized(decodedText);
    return;
  }

  await registerSale({ ...classified, quantita: readQuantita() });
}

function setupCameraControls() {
  torchOn = false;
  btnTorch.textContent = 'Torcia';

  const zoomFeature = getZoomFeature();
  const zoomSupported = Boolean(
    zoomFeature && zoomFeature.isSupported() && zoomFeature.max() > zoomFeature.min()
  );
  zoomControl.hidden = !zoomSupported;
  zoomHint.hidden = !zoomSupported;
  if (zoomSupported) {
    zoomRange.min = String(zoomFeature.min());
    zoomRange.max = String(zoomFeature.max());
    zoomRange.step = String(zoomFeature.step());
    zoomRange.value = String(zoomFeature.min());
    zoomRange.oninput = () => {
      zoomFeature.apply(Number(zoomRange.value));
    };
  }

  const torchFeature = getTorchFeature();
  const torchSupported = Boolean(torchFeature && torchFeature.isSupported());
  btnTorch.hidden = !torchSupported;
  if (torchSupported) {
    btnTorch.onclick = () => {
      torchOn = !torchOn;
      torchFeature.apply(torchOn);
      btnTorch.textContent = torchOn ? 'Torcia (accesa)' : 'Torcia';
    };
  }

  cameraControls.hidden = !(zoomSupported || torchSupported);
}

async function beginScan() {
  eanCaptureMode = false;
  // La quantità torna a 1 a ogni nuova scansione: lasciarla ferma su 5 dopo
  // una vendita multipla è il modo più semplice per registrarne altri 5 per
  // sbaglio, e dall'app una vendita non si annulla.
  setQuantita(QUANTITA_MIN);
  showView('scanner');
  cameraControls.hidden = true;
  scanning = true;

  try {
    await startScanner(READER_ELEMENT_ID, handleDecoded);
    setupCameraControls();
  } catch {
    scanning = false;
    showView('result');
    renderMessage('error-message', 'Impossibile accedere alla fotocamera.');
  }
}

function showLoginView() {
  scanning = false;
  eanCaptureMode = false;
  pendingEanFix = null;
  loginError.hidden = true;
  loginForm.reset();
  showView('login');
}

btnRescan.addEventListener('click', () => {
  beginScan();
});

if (quantitaDisponibile) {
  btnQuantitaMeno.addEventListener('click', () => {
    setQuantita(readQuantita() - 1);
  });

  btnQuantitaPiu.addEventListener('click', () => {
    setQuantita(readQuantita() + 1);
  });

  // Riporta nell'intervallo quello che è stato digitato a mano, appena il
  // campo perde il fuoco: l'operatore vede subito il valore che verrà
  // registrato.
  quantitaInput.addEventListener('blur', () => {
    setQuantita(readQuantita());
  });
}

btnLogout.addEventListener('click', async () => {
  await stopScanner();
  await logout();
  showLoginView();
});

loginForm.addEventListener('submit', async (event) => {
  event.preventDefault();
  loginError.hidden = true;

  const email = document.getElementById('login-email').value;
  const password = document.getElementById('login-password').value;

  const submitButton = loginForm.querySelector('button[type="submit"]');
  submitButton.disabled = true;

  try {
    const { ok, data } = await login(email, password);
    if (ok && data.success) {
      beginScan();
    } else {
      loginError.textContent = data.message || 'Credenziali non valide.';
      loginError.hidden = false;
    }
  } catch {
    loginError.textContent = 'Errore di rete. Riprova.';
    loginError.hidden = false;
  } finally {
    submitButton.disabled = false;
  }
});

registerServiceWorker();
setupInstallPrompt(
  document.getElementById('install-banner'),
  document.getElementById('btn-install'),
  document.getElementById('btn-install-dismiss')
);
setupUpdateNotification(
  document.getElementById('update-banner'),
  document.getElementById('btn-update')
);

(async () => {
  const { ok } = await me();
  if (ok) {
    beginScan();
  } else {
    showLoginView();
  }
})();
