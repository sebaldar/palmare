// Chiamate all'API di inventario (sessione cookie-based, stessa origin).

const BASE = '/api/inventario';

/**
 * Identifica il *tentativo di scrittura*, non la singola richiesta HTTP: se
 * la risposta si perde e l'operatore riprova, la chiave resta la stessa e il
 * backend restituisce l'esito originale invece di scrivere una seconda riga
 * sul file. getRandomValues (a differenza di randomUUID) è disponibile anche
 * fuori da un contesto sicuro, es. in test su http://10.10.0.4:8186.
 */
export function newIdempotencyKey() {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

async function json(response) {
  const data = await response.json();
  return { ok: response.ok, status: response.status, data };
}

export async function elencoFile() {
  return json(await fetch(`${BASE}/file`, { credentials: 'same-origin' }));
}

/**
 * @param {string} nome
 * @param {boolean} crea true per creare un file nuovo, false per riprenderne uno
 */
export async function selezionaFile(nome, crea) {
  return json(
    await fetch(`${BASE}/file`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ nome, crea }),
    })
  );
}

export function urlDownload(nome) {
  return `${BASE}/file/${encodeURIComponent(nome)}/download`;
}

/**
 * Scrive una scansione. `payload` è già completo di quantità e chiave di
 * idempotenza: chi chiama decide quando la chiave cambia, perché è lì che
 * sta la differenza fra "riprova la stessa scansione" e "conta un altro
 * pezzo".
 */
export async function scan(payload) {
  return json(
    await fetch(`${BASE}/scan`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    })
  );
}

export async function scanConEan(payload) {
  return json(
    await fetch(`${BASE}/scan/ean`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    })
  );
}

/**
 * Condivisione del file (iOS, Android): manda il contenuto a Mail, WhatsApp,
 * File… È l'alternativa al link di download, che in una PWA installata su
 * iOS si comporta in modo capriccioso — a volte apre una scheda vuota, a
 * volte non fa nulla di visibile.
 *
 * @returns {Promise<boolean>} false se la condivisione non è disponibile o
 *          l'utente l'ha annullata: chi chiama ricade sul link.
 */
export async function condividiFile(nome) {
  if (typeof navigator.share !== 'function' || typeof File !== 'function') {
    return false;
  }

  const response = await fetch(urlDownload(nome), { credentials: 'same-origin' });
  if (!response.ok) {
    return false;
  }

  const file = new File([await response.blob()], `${nome}.txt`, { type: 'text/plain' });

  if (typeof navigator.canShare === 'function' && !navigator.canShare({ files: [file] })) {
    return false;
  }

  try {
    await navigator.share({ files: [file], title: `${nome}.txt` });
    return true;
  } catch {
    // Compreso l'annullamento da parte dell'utente: non è un errore da
    // mostrare, e il link di download resta lì.
    return false;
  }
}
