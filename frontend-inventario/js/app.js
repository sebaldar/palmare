import { classifyDecodedText, getTorchFeature, getZoomFeature, startScanner, stopScanner } from './scanner.js';
import { registerServiceWorker, setupInstallPrompt, setupUpdateNotification } from './pwa.js';
import { login, logout, me } from './auth.js';
import {
  condividiFile,
  elencoFile,
  newIdempotencyKey,
  scan,
  scanConEan,
  selezionaFile,
  urlDownload,
} from './inventario.js';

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
const fileView = document.getElementById('file-view');
const scannerView = document.getElementById('scanner-view');
const resultView = document.getElementById('result-view');
const resultContent = document.getElementById('result-content');
const btnRescan = document.getElementById('btn-rescan');
const btnLogout = document.getElementById('btn-logout');
const btnFile = document.getElementById('btn-file');
const loginForm = document.getElementById('login-form');
const loginError = document.getElementById('login-error');
const nuovoFileForm = document.getElementById('nuovo-file-form');
const nuovoFileNome = document.getElementById('nuovo-file-nome');
const nuovoFileError = document.getElementById('nuovo-file-error');
const fileList = document.getElementById('file-list');
const fileVuoto = document.getElementById('file-vuoto');
const fileAttivoLabel = document.getElementById('file-attivo');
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
// da inserire nel form "Inserisci EAN" invece di avviare un conteggio.
let eanCaptureMode = false;
// Prodotto (fornitore/merce) in attesa di correzione EAN, impostato quando
// l'API risponde action:"ean_required".
let pendingEanFix = null;
// Nome del file su cui si sta contando. Lo decide il server (sta in
// sessione): qui è solo la copia da mostrare a schermo.
let fileAttivo = null;

function readQuantita() {
  const value = Number.parseInt(quantitaInput.value, 10);
  if (!Number.isFinite(value)) {
    return QUANTITA_MIN;
  }

  return Math.min(Math.max(value, QUANTITA_MIN), QUANTITA_MAX);
}

function setQuantita(value) {
  quantitaInput.value = String(Math.min(Math.max(value, QUANTITA_MIN), QUANTITA_MAX));
}

function clearChildren(element) {
  while (element.firstChild) {
    element.removeChild(element.firstChild);
  }
}

function showView(view) {
  loginView.hidden = view !== 'login';
  fileView.hidden = view !== 'file';
  scannerView.hidden = view !== 'scanner';
  resultView.hidden = view !== 'result';
  btnLogout.hidden = view === 'login';
  // "File" torna all'elenco: non ha senso prima di aver fatto login, e
  // nell'elenco ci si è già.
  btnFile.hidden = view === 'login' || view === 'file';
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

// ---------------------------------------------------------------------------
// Scelta del file
// ---------------------------------------------------------------------------

function renderFileList(files) {
  clearChildren(fileList);
  fileVuoto.hidden = files.length > 0;

  for (const file of files) {
    const riga = document.createElement('li');
    riga.className = 'file-riga';

    const info = document.createElement('div');
    info.className = 'file-info';

    const nome = document.createElement('p');
    nome.className = 'file-nome';
    nome.textContent = file.nome;
    info.appendChild(nome);

    const meta = document.createElement('p');
    meta.className = 'file-meta';
    meta.textContent = `${file.righe} scansioni · ${file.pezzi} pezzi · ${file.aggiornato_il}`;
    info.appendChild(meta);

    riga.appendChild(info);

    const azioni = document.createElement('div');
    azioni.className = 'file-azioni';

    // Link vero e non fetch: è il download che funziona ovunque, compreso il
    // desktop, senza passare per un blob che iOS non sempre gradisce.
    const download = document.createElement('a');
    download.className = 'btn-icona';
    download.href = urlDownload(file.nome);
    download.download = `${file.nome}.txt`;
    download.textContent = '↓';
    download.title = 'Scarica il file';
    download.setAttribute('aria-label', `Scarica ${file.nome}`);
    // In una PWA installata su iOS il download è capriccioso: si prova prima
    // la condivisione nativa (Mail, WhatsApp, File) e si ricade sul link solo
    // se non è disponibile o viene annullata.
    download.addEventListener('click', async (event) => {
      event.preventDefault();
      if (!(await condividiFile(file.nome))) {
        window.location.href = download.href;
      }
    });
    azioni.appendChild(download);

    const apri = document.createElement('button');
    apri.type = 'button';
    apri.className = 'btn-icona';
    apri.textContent = '▸';
    apri.title = 'Riprendi questo file';
    apri.setAttribute('aria-label', `Riprendi ${file.nome}`);
    apri.addEventListener('click', () => apriFile(file.nome, false));
    azioni.appendChild(apri);

    riga.appendChild(azioni);
    fileList.appendChild(riga);
  }
}

async function showFileView() {
  await stopScanner();
  scanning = false;
  eanCaptureMode = false;
  pendingEanFix = null;
  nuovoFileError.hidden = true;
  showView('file');

  try {
    const { status, data } = await elencoFile();
    if (status === 401) {
      showLoginView();
      return;
    }
    if (!data.success) {
      renderFileError(data.message || 'Impossibile leggere l\'elenco dei file.');
      return;
    }

    fileAttivo = data.attivo;
    renderFileList(data.files);
    // Nome proposto per un file nuovo: la data di oggi è quello che serve nove
    // volte su dieci, e resta modificabile.
    if (nuovoFileNome.value === '') {
      nuovoFileNome.value = `inventario-${new Date().toLocaleDateString('sv-SE')}`;
    }
  } catch {
    renderFileError('Errore di rete: impossibile leggere l\'elenco dei file.');
  }
}

function renderFileError(testo) {
  nuovoFileError.textContent = testo;
  nuovoFileError.hidden = false;
}

async function apriFile(nome, crea) {
  nuovoFileError.hidden = true;

  try {
    const { status, data } = await selezionaFile(nome, crea);
    if (status === 401) {
      showLoginView();
      return;
    }
    if (!data.success) {
      renderFileError(data.message || 'Impossibile aprire il file.');
      return;
    }

    fileAttivo = data.attivo;
    aggiornaEtichettaFile(data.riepilogo);
    beginScan();
  } catch {
    renderFileError('Errore di rete: riprova.');
  }
}

function aggiornaEtichettaFile(riepilogo) {
  clearChildren(fileAttivoLabel);
  fileAttivoLabel.append('File: ');
  const nome = document.createElement('strong');
  nome.textContent = fileAttivo ?? '—';
  fileAttivoLabel.appendChild(nome);

  if (riepilogo) {
    fileAttivoLabel.append(` · ${riepilogo.righe} scansioni · ${riepilogo.pezzi} pezzi`);
  }
}

// ---------------------------------------------------------------------------
// Conteggio
// ---------------------------------------------------------------------------

function renderCountRegistered(product, conteggio) {
  clearChildren(resultContent);

  const card = document.createElement('div');
  card.className = 'product-card count-registered';
  appendProductInfo(card, product);

  const ean = document.createElement('p');
  ean.className = 'product-ean';
  ean.textContent = `EAN: ${product.codice_ean ?? 'n/d'}`;
  card.appendChild(ean);

  const esito = document.createElement('p');
  esito.className = 'conteggio-esito';
  esito.textContent =
    conteggio.quantita > 0
      ? `Contati ora: ${conteggio.quantita} pezzi`
      : `Corretti ora: ${conteggio.quantita} pezzi`;
  card.appendChild(esito);

  const totale = document.createElement('p');
  totale.className = 'conteggio-riga';
  totale.textContent = `Totale di questo articolo nel file: ${conteggio.totale_articolo}`;
  card.appendChild(totale);

  // Il confronto con la giacenza del gestionale è il motivo per cui si fa un
  // inventario: mostrarlo subito evita di doverlo ricostruire dopo, riga per
  // riga, su due elenchi diversi.
  if (product.esistente !== null && product.esistente !== undefined) {
    const confronto = document.createElement('p');
    const scarto = conteggio.totale_articolo - product.esistente;
    confronto.className = scarto === 0 ? 'conteggio-riga' : 'warning-message confronto-giacenza';
    confronto.textContent =
      scarto === 0
        ? `In linea con il gestionale (${product.esistente})`
        : `Gestionale: ${product.esistente} — differenza ${scarto > 0 ? '+' : ''}${scarto}`;
    card.appendChild(confronto);
  }

  const file = document.createElement('p');
  file.className = 'conteggio-riga';
  file.textContent = `${conteggio.file}: ${conteggio.righe} scansioni, ${conteggio.pezzi} pezzi`;
  card.appendChild(file);

  // Correzione: una riga con numero negativo, non la cancellazione della
  // precedente. Il file resta la sequenza reale delle scansioni, e questo è
  // l'unico modo per disfare un conteggio dall'app.
  const azioni = document.createElement('div');
  azioni.className = 'conteggio-azioni';

  const annulla = document.createElement('button');
  annulla.type = 'button';
  annulla.className = 'btn btn-secondary';
  annulla.textContent = `Annulla (${-conteggio.quantita})`;
  annulla.addEventListener('click', () => {
    annulla.disabled = true;
    sendWrite(scan, {
      type: 'qr',
      fornitore: product.fornitore,
      merce: product.merce,
      quantita: -conteggio.quantita,
      idempotency_key: newIdempotencyKey(),
    });
  });
  azioni.appendChild(annulla);

  card.appendChild(azioni);

  resultContent.appendChild(card);
}

function renderEanRequired(product, quantita, prefill) {
  // Il prodotto completo viene conservato: la schermata di conferma va
  // ripresentata con descrizione e prezzo dopo la scansione dell'EAN, perché
  // qui l'operatore sta autorizzando una modifica permanente all'anagrafica
  // del gestionale e deve vedere su quale articolo la sta facendo.
  pendingEanFix = { fornitore: product.fornitore, merce: product.merce, product, quantita };

  clearChildren(resultContent);

  const card = document.createElement('div');
  card.className = 'product-card';
  appendProductInfo(card, product);

  const warning = document.createElement('p');
  warning.className = 'warning-message';
  warning.textContent =
    'EAN mancante o non valido per questo prodotto: inseriscilo per poterlo contare. Il codice EAN è la chiave con cui il file viene riletto dal gestionale.';
  card.appendChild(warning);

  if (quantita !== 1) {
    const pezzi = document.createElement('p');
    pezzi.className = 'product-quantita';
    pezzi.textContent = `Da contare: ${quantita} pezzi`;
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

function handleApiResult(status, data, quantita) {
  if (status === 401) {
    showLoginView();
    return;
  }

  // Il file di lavoro è sparito o la sessione è ripartita: si torna
  // all'elenco, che è l'unico posto da cui si può ripartire davvero.
  if (data.code === 'NO_FILE_SELECTED' || data.code === 'FILE_NOT_FOUND') {
    showFileView().then(() => renderFileError(data.message));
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
  fileAttivo = data.conteggio.file;
  aggiornaEtichettaFile({ righe: data.conteggio.righe, pezzi: data.conteggio.pezzi });
  renderCountRegistered(data.product, data.conteggio);
}

/**
 * Invia una scrittura e, se la rete cade, offre un "Riprova" che rispedisce
 * *esattamente* la stessa richiesta — stessa chiave di idempotenza compresa.
 * È il punto in cui la protezione contro i doppi conteggi diventa reale:
 * riscansionare il prodotto genererebbe invece una chiave nuova, e una
 * seconda riga sul file.
 */
async function sendWrite(chiamata, payload) {
  showView('result');
  renderMessage('status-message', 'Scrittura in corso...');

  try {
    const { status, data } = await chiamata(payload);
    handleApiResult(status, data, payload.quantita);
  } catch {
    renderNetworkRetry(chiamata, payload);
  }
}

function renderNetworkRetry(chiamata, payload) {
  clearChildren(resultContent);

  const message = document.createElement('p');
  message.className = 'error-message';
  message.textContent = 'Errore di rete: non è stato possibile confermare la scrittura.';
  resultContent.appendChild(message);

  const hint = document.createElement('p');
  hint.className = 'hint';
  hint.textContent = 'Tocca "Riprova": il pezzo non verrà contato due volte.';
  resultContent.appendChild(hint);

  const retry = document.createElement('button');
  retry.type = 'button';
  retry.className = 'btn btn-primary';
  retry.textContent = 'Riprova';
  retry.addEventListener('click', () => sendWrite(chiamata, payload));
  resultContent.appendChild(retry);
}

async function confirmEanFix(ean) {
  if (!pendingEanFix) {
    return;
  }

  await sendWrite(scanConEan, {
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
      renderEanRequired(pendingEanFix.product, pendingEanFix.quantita, normalizeEan(trimmed) ?? '');
    }
    return;
  }

  const classified = classifyDecodedText(decodedText);

  if (!classified) {
    showView('result');
    renderUnrecognized(decodedText);
    return;
  }

  await sendWrite(scan, {
    ...classified,
    quantita: readQuantita(),
    idempotency_key: newIdempotencyKey(),
  });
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
  // un conteggio multiplo è il modo più semplice per contarne altri 5 per
  // sbaglio.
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
  fileAttivo = null;
  loginError.hidden = true;
  loginForm.reset();
  showView('login');
}

btnRescan.addEventListener('click', () => {
  beginScan();
});

btnFile.addEventListener('click', () => {
  showFileView();
});

btnQuantitaMeno.addEventListener('click', () => {
  setQuantita(readQuantita() - 1);
});

btnQuantitaPiu.addEventListener('click', () => {
  setQuantita(readQuantita() + 1);
});

// Riporta nell'intervallo quello che è stato digitato a mano, appena il campo
// perde il fuoco: l'operatore vede subito il valore che verrà contato.
quantitaInput.addEventListener('blur', () => {
  setQuantita(readQuantita());
});

nuovoFileForm.addEventListener('submit', (event) => {
  event.preventDefault();
  const nome = nuovoFileNome.value.trim();
  if (nome === '') {
    return;
  }
  apriFile(nome, true);
});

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
      showFileView();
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
    // Si riparte SEMPRE dall'elenco, anche con un file già attivo in
    // sessione: a inventario iniziato la prima cosa da verificare è su quale
    // file si sta per scrivere.
    await showFileView();
  } else {
    showLoginView();
  }
})();
