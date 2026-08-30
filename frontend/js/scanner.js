// Wrapper attorno alla libreria html5-qrcode (vendorizzata in js/vendor/) e
// logica di discriminazione del testo decodificato (EAN vs QR fornitore/merce).

let html5QrCode = null;

// Limiti delle colonne in anagrafica (merci.codice_fornitore varchar(6),
// merci.codice_merce varchar(15)), gli stessi di ProductCodeNormalizer lato
// server: qui servono a disambiguare il formato compatto, non a validare.
const MAX_FORNITORE = 6;
const MAX_MERCE = 15;

/**
 * Controllo strutturale di un codice fornitore/merce, speculare a
 * ProductCodeNormalizer::normalize(). Deliberatamente senza whitelist di
 * caratteri: l'anagrafica legacy usa punteggiatura arbitraria nei codici
 * (spazio, ".", "/", ";", "_", ...) e un pattern come ^[A-Za-z0-9-]+$
 * scarterebbe il 6% del catalogo — è esattamente il difetto corretto lato
 * server (vedi audit/audit-2026-08-06.md §13), da non reintrodurre qui.
 *
 * @param {string} value
 * @param {number} maxLength
 * @returns {string | null}
 */
function normalizeCode(value, maxLength) {
  // trim() rimuove anche lo spazio unificatore U+00A0, presente in una
  // manciata di codici e privo di significato.
  const code = value.trim();

  if (code === '' || code.length > maxLength) {
    return null;
  }

  // Un carattere di controllo in un codice non può comparire: è sintomo di
  // una scansione corrotta.
  if (/[\p{Cc}\p{Cf}]/u.test(code)) {
    return null;
  }

  return code;
}

/**
 * Formati QR riconosciuti, in ordine di preferenza:
 *   1. compatto  "DJE:VWS5-EX5N"  (etichette nuove)
 *   2. URL       "www.example.com/QRCODE/?fornitore=DJE&merce=VWS5-EX5N"
 *      (etichette già stampate: va tenuto finché sono in circolazione)
 *
 * @param {string} text
 * @returns {{type: 'ean', code: string} | {type: 'qr', fornitore: string, merce: string} | null}
 */
export function classifyDecodedText(text) {
  const trimmed = text.trim();

  if (/^\d{8}$|^\d{13}$/.test(trimmed)) {
    return { type: 'ean', code: trimmed };
  }

  // 12 cifre = UPC-A, il formato americano: i lettori lo restituiscono così,
  // mentre l'anagrafica lo memorizza quasi sempre con lo zero davanti, nella
  // forma EAN-13. La corrispondenza è esatta, non è un'euristica. Senza
  // questa conversione la scansione veniva scartata qui, e l'articolo
  // sembrava inesistente pur essendo censito nel gestionale.
  if (/^\d{12}$/.test(trimmed)) {
    return { type: 'ean', code: `0${trimmed}` };
  }

  // Le etichette stampano l'URL senza schema (es. "www.example.com/QRCODE/?...");
  // new URL() lo rifiuta come riferimento relativo, quindi ritentiamo con
  // https:// prima di arrenderci.
  let url;
  try {
    url = new URL(trimmed);
  } catch {
    try {
      url = new URL(`https://${trimmed}`);
    } catch {
      url = null;
    }
  }

  if (url) {
    const params = url.searchParams;
    if (params.has('fornitore') && params.has('merce')) {
      return { type: 'qr', fornitore: params.get('fornitore'), merce: params.get('merce') };
    }
  }

  // Formato compatto "fornitore:merce", molto più corto dell'URL: a parità di
  // millimetri i moduli del QR restano molto più grandi (21x21 invece di
  // 33x33 quando i codici sono in maiuscolo), che sulle etichette piccole è
  // la differenza fra leggibile e no.
  //
  // Il ':' come separatore non è ambiguo: nel censimento dei caratteri usati
  // dall'anagrafica (audit §13) non compare in nessuno dei 75.726 codici.
  // Il controllo su hostname distingue un vero URL da un codice: "DJE:VWS5"
  // viene interpretato da new URL() come schema "dje:" e resta senza host,
  // mentre "http://a.co" un host ce l'ha. Senza questa guardia un QR con un
  // URL qualsiasi verrebbe scambiato per una coppia di codici.
  if (!url || url.hostname === '') {
    const parts = trimmed.split(':');
    if (parts.length === 2) {
      const fornitore = normalizeCode(parts[0], MAX_FORNITORE);
      const merce = normalizeCode(parts[1], MAX_MERCE);

      if (fornitore !== null && merce !== null) {
        return { type: 'qr', fornitore, merce };
      }
    }
  }

  return null;
}

/**
 * @param {string} elementId
 * @param {(decodedText: string) => void} onDecoded
 */
export async function startScanner(elementId, onDecoded) {
  html5QrCode = new Html5Qrcode(elementId, {
    // Nessun formatsToSupport esplicito: la libreria scansiona sia QR che
    // EAN-13/EAN-8 (ed altri barcode 1D) per default.
    // Su browser che espongono la BarcodeDetector nativa (es. Chrome
    // Android) il riconoscimento di barcode piccoli/di bassa qualità è
    // sensibilmente più affidabile del solo decoder JS.
    useBarCodeDetectorIfSupported: true,
  });

  await html5QrCode.start(
    {
      facingMode: 'environment',
    },
    {
      fps: 10,
      // Area di scansione ampia: su etichette piccole (EAN) serve più
      // margine per inquadrare l'intero barcode a distanza ravvicinata.
      qrbox: { width: 280, height: 200 },
      // Richiede al browser una risoluzione video più alta di quella di
      // default (spesso 640x480): indispensabile per risolvere le barre
      // sottili di un EAN stampato su etichette piccole.
      videoConstraints: {
        facingMode: 'environment',
        width: { ideal: 1920 },
        height: { ideal: 1080 },
        // Su codici molto piccoli (QR ~17mm) il fuoco automatico "single-shot"
        // di alcuni dispositivi non ricalcola a distanza ravvicinata dopo il
        // primo lock: continuous costringe la fotocamera a rifocheggiare ad
        // ogni frame. Ignorato senza errori sui dispositivi che non lo supportano.
        advanced: [{ focusMode: 'continuous' }],
      },
    },
    (decodedText) => onDecoded(decodedText),
    () => {
      // Frame senza codice leggibile: nessuna azione, si continua a scansionare.
    }
  );
}

/**
 * Feature di zoom del track video attivo (se supportata dal dispositivo).
 * Utile per etichette molto piccole, dove serve avvicinarsi oltre la
 * distanza minima di messa a fuoco della fotocamera: lo zoom digitale del
 * sensore permette di inquadrare da vicino restando a fuoco.
 * @returns {{isSupported: () => boolean, min: () => number, max: () => number, step: () => number, apply: (value: number) => Promise<void>} | null}
 */
export function getZoomFeature() {
  if (!html5QrCode) {
    return null;
  }

  try {
    return html5QrCode.getRunningTrackCapabilities().zoomFeature();
  } catch {
    return null;
  }
}

/**
 * Feature torcia del track video attivo (se supportata dal dispositivo).
 * @returns {{isSupported: () => boolean, apply: (value: boolean) => Promise<void>} | null}
 */
export function getTorchFeature() {
  if (!html5QrCode) {
    return null;
  }

  try {
    return html5QrCode.getRunningTrackCapabilities().torchFeature();
  } catch {
    return null;
  }
}

export async function stopScanner() {
  if (!html5QrCode) {
    return;
  }

  const instance = html5QrCode;
  html5QrCode = null;

  try {
    await instance.stop();
    instance.clear();
  } catch {
    // Lo scanner potrebbe essere già stato fermato: nessuna azione necessaria.
  }
}
