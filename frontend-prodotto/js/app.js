import { classifyDecodedText, getTorchFeature, getZoomFeature, startScanner, stopScanner } from './scanner.js';
import { registerServiceWorker, setupInstallPrompt, setupUpdateNotification } from './pwa.js';

const READER_ELEMENT_ID = 'reader';

const scannerView = document.getElementById('scanner-view');
const resultView = document.getElementById('result-view');
const resultContent = document.getElementById('result-content');
const btnRescan = document.getElementById('btn-rescan');
const cameraControls = document.getElementById('camera-controls');
const zoomControl = document.getElementById('zoom-control');
const zoomRange = document.getElementById('zoom-range');
const zoomHint = document.getElementById('zoom-hint');
const btnTorch = document.getElementById('btn-torch');

let torchOn = false;

let scanning = false;

function clearChildren(element) {
  while (element.firstChild) {
    element.removeChild(element.firstChild);
  }
}

function showResultView() {
  scannerView.hidden = true;
  resultView.hidden = false;
}

function renderUnrecognized(rawText) {
  clearChildren(resultContent);

  const message = document.createElement('p');
  message.className = 'error-message';
  message.textContent = 'Codice non riconosciuto';
  resultContent.appendChild(message);

  // Diagnostica: mostra il testo grezzo decodificato (nessuna chiamata API
  // per uno "sconosciuto", per specifica) per capire cosa contiene davvero
  // il codice fisico senza bisogno di strumenti da sviluppatore sul telefono.
  const raw = document.createElement('p');
  raw.className = 'raw-code';
  raw.textContent = rawText;
  resultContent.appendChild(raw);
}

function renderMessage(className, text) {
  clearChildren(resultContent);
  const p = document.createElement('p');
  p.className = className;
  p.textContent = text;
  resultContent.appendChild(p);
}

function renderProduct(product) {
  clearChildren(resultContent);

  const card = document.createElement('div');
  card.className = 'product-card';

  const dittaRow = document.createElement('p');
  dittaRow.className = 'product-ditta-row';

  const ditta = document.createElement('span');
  ditta.className = 'product-ditta';
  ditta.textContent = product.ditta;
  dittaRow.appendChild(ditta);

  const codice = document.createElement('span');
  codice.className = 'product-codice';
  codice.textContent = `Cod. ${product.fornitore} / ${product.merce}`;
  dittaRow.appendChild(codice);

  card.appendChild(dittaRow);

  const descr = document.createElement('p');
  descr.className = 'product-descr';
  descr.textContent = product.descr_breve;
  card.appendChild(descr);

  const prezzo = document.createElement('p');
  prezzo.className = 'product-prezzo';
  prezzo.textContent = `${product.prezzo_offline} €`;
  card.appendChild(prezzo);

  // immagine_url può mancare (prodotto presente in merci ma non in extmerci):
  // mostrata solo se presente, nessun placeholder.
  if (product.immagine_url) {
    const img = document.createElement('img');
    img.className = 'product-image';
    img.src = product.immagine_url;
    img.alt = product.descr_breve;
    img.loading = 'lazy';
    card.appendChild(img);
  }

  const ean = document.createElement('p');
  ean.className = 'product-ean';
  ean.textContent = `EAN: ${product.codice_ean}`;
  card.appendChild(ean);

  const quantita = document.createElement('p');
  quantita.className = 'product-quantita';
  quantita.textContent = `Q.tà in magazzino: ${product.esistente ?? 'n/d'}`;
  card.appendChild(quantita);

  resultContent.appendChild(card);
}

async function lookupProduct(payload) {
  renderMessage('status-message', 'Ricerca in corso...');
  showResultView();

  try {
    const response = await fetch('/api/product', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });

    const data = await response.json();

    if (data.success) {
      renderProduct(data.product);
    } else {
      renderMessage('error-message', data.message || 'Errore.');
    }
  } catch {
    renderMessage('error-message', 'Errore di rete. Riprova.');
  }
}

async function handleDecoded(decodedText) {
  if (!scanning) {
    return;
  }
  scanning = false;
  await stopScanner();

  const classified = classifyDecodedText(decodedText);

  if (!classified) {
    showResultView();
    renderUnrecognized(decodedText);
    return;
  }

  await lookupProduct(classified);
}

function setupCameraControls() {
  torchOn = false;
  btnTorch.textContent = 'Torcia';

  const zoomFeature = getZoomFeature();
  // isSupported() verifica solo che la chiave "zoom" esista nelle
  // capabilities del track, non che sia effettivamente regolabile: su alcuni
  // dispositivi min === max (nessun range reale), il che renderebbe lo
  // slider visibile ma bloccato (min=max => il cursore non si può spostare).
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
  resultView.hidden = true;
  scannerView.hidden = false;
  cameraControls.hidden = true;
  scanning = true;

  try {
    await startScanner(READER_ELEMENT_ID, handleDecoded);
    setupCameraControls();
  } catch {
    scanning = false;
    showResultView();
    renderMessage('error-message', 'Impossibile accedere alla fotocamera.');
  }
}

btnRescan.addEventListener('click', () => {
  beginScan();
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

beginScan();
