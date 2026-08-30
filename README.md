# PALMARE — le app da telefono di un negozio

> **Cos'è questo repository.** Il codice di tre Progressive Web App in esercizio
> in un negozio al dettaglio, pubblicato come riferimento. È una copia
> ripulita: domini, indirizzi, nomi di schema e utenze del database sono
> sostituiti da segnaposto, e ne sono esclusi i manuali per il personale e
> l'audit di sicurezza, che descrivono un'installazione specifica.
>
> Non è un prodotto installabile così com'è, e non è un framework: è un sistema
> reale, con le sue scelte e i suoi limiti dichiarati. La parte che vale la
> pena leggere, più del codice, sono i **commenti**: quasi ogni decisione non
> ovvia porta con sé il perché, spesso con la data e il guasto che l'ha
> provocata.
>
> Alcune cose vanno decise da chi lo adotta e sono segnate come tali —
> il canale di notifica degli avvisi (`deploy/check-gestionale.sh`), le utenze
> del database (`sql/`) e la configurazione del reverse proxy.


Le applicazioni che si usano **su un telefono, in negozio, con l'articolo in
mano**: fotocamera, scanner EAN/QR, un operatore per volta. Non è una libreria
di codice condiviso, è un'unica unità di rilascio — stessa immagine del
backend, stessi operatori, stesso `docker compose up`.

| app | dominio | porta | login | scrive sul gestionale |
|---|---|---|---|---|
| **VENDITE** | `vendite.example.com` | 8182 | sì | sì — vendite e giacenza |
| **INVENTARIO** | `inventario.example.com` | 8186 | sì | solo `merci.codice_EAN` |
| **PRODOTTO** | `prodotto.example.com` | 8181 | **no, è pubblica** | no, sola lettura |

Stack comune: PHP 8.3 + Repository Pattern, PDO, Nginx + PHP-FPM
containerizzati, PWA vanilla JS, nessun framework. Tutte e tre passano da una
mesh WireGuard e da un reverse proxy esterno a Docker.

**PRODOTTO è il caso speciale**: è l'unica senza autenticazione, quindi
l'unica che un cliente può usare. Da lì discende tutto ciò che la distingue —
rete Docker propria, nessun accesso al volume delle credenziali, nessuna rotta
`/api/auth` nemmeno registrata, limiti per IP più stretti.

## VENDITE — registrazione vendite

Progressive Web App per la registrazione delle vendite tramite scansione
codici EAN e QR prodotto, in tempo reale sul gestionale legacy. È l'unica
delle tre che **scrive davvero** sul gestionale, e richiede un **login
email/password**.

### Perimetro sul database, dal 30 agosto 2026

Si collega con `vendite_app`, utenza dedicata che esiste solo su
`10.10.0.4` (WireGuard) e che può fare esattamente ciò che l'applicazione fa,
ricavato dalle sue istruzioni SQL e non da una stima
(`sql/005_utente_vendite.sql`):

```
GRANT SELECT                             ON merci
GRANT UPDATE (codice_EAN, esistente)     ON merci
GRANT SELECT, INSERT                     ON vendite
GRANT UPDATE (numero)                    ON vendite
```

Gli `UPDATE` sono **di colonna** in entrambe le tabelle: prezzo e descrizione
dell'articolo sono intoccabili, e l'importo e la data di una vendita già
registrata non sono riscrivibili. Nessun `DELETE` da nessuna parte —
l'applicazione non cancella mai nulla e non deve poterlo fare per errore.

Controprova sul database di produzione:

| tentativo | esito |
|---|---|
| leggere l'anagrafica, scalare la giacenza, incrementare una vendita | ✅ |
| cambiare prezzo o descrizione | 🚫 `ERROR 1143` (colonna) |
| riscrivere importo o data di una vendita | 🚫 `ERROR 1143` (colonna) |
| cancellare una vendita o un articolo | 🚫 `ERROR 1142` |
| leggere `clienti` o `ordini_web` | 🚫 `ERROR 1142` |

Verificata anche la sequenza completa di una vendita reale — `GET_LOCK`,
`SELECT … FOR UPDATE`, `INSERT`, decremento della giacenza — chiusa da un
`ROLLBACK`: la giacenza è rimasta invariata.

Da questa data **`app_generale`, che ha `ALL PRIVILEGES` sull'intero schema,
non è più usata da nessuna delle tre applicazioni**. Resta solo come via di
emergenza se il tunnel WireGuard cade, ed è l'unica utenza che conserva un
accesso da Internet (procedura in `.env`).

## Architettura

```
Internet → WireGuard → Reverse Proxy → Nginx frontend (8182) → FastCGI → PHP-FPM → MariaDB remoto (legacy) + SQLite locale (auth)
```

- **frontend**: `nginx:1.27-alpine`, serve la PWA e inoltra `/api/` al
  backend via FastCGI. Pubblica la porta **8182** (diversa da PRODOTTO,
  8181, per poter coesistere sullo stesso host) vincolata all'IP
  dell'interfaccia WireGuard (`FRONTEND_BIND_IP`), mai su `0.0.0.0`.
- **backend**: `php:8.3-fpm-alpine`, API REST in PHP 8.3 (MVC + Repository
  Pattern, PDO con prepared statement). Due connessioni distinte:
  - **MariaDB remoto** (`db.example.com`/`gestionale`): tabelle
    legacy `merci` e `vendite`, condivise col resto del gestionale.
  - **SQLite locale** (volume Docker `auth_data`): credenziali operatore
    (email/password), **deliberatamente separato** dal DB legacy — non è
    dato applicativo del gestionale.
- **database legacy**: MariaDB remoto, non containerizzato, invariato salvo
  due indici additivi (vedi [Migrazione indici](#migrazione-indici-legacy)).

Container: immagini a tag pinnato, `restart: unless-stopped`, healthcheck
dedicato, log su volumi Docker, filesystem radice in sola lettura
(`read_only: true`) con `tmpfs`/volumi dedicati per le directory scrivibili
necessarie (log, sessioni PHP su tmpfs, store SQLite su volume persistente),
`cap_drop: [ALL]` e `no-new-privileges`.

## Struttura del repository

```
.
├── docker-compose.yml
├── .env.example
├── docker/
│   ├── frontend/             Dockerfile, nginx.conf, security-headers.conf
│   ├── inventario-frontend/  Dockerfile, nginx.conf (porta 8186)
│   ├── prodotto-frontend/    Dockerfile, nginx.conf (8181), CSP propria
│   └── backend/              Dockerfile, php.ini, www.conf, healthcheck.sh
├── sql/                      Migrazioni e utenze sul DB legacy (vedi sotto)
├── frontend/                 PWA VENDITE, e base condivisa con le altre due
├── frontend-inventario/      SOLO ciò che in INVENTARIO differisce
├── frontend-prodotto/        SOLO ciò che in PRODOTTO differisce
└── backend/                  API PHP 8.3, tutte e tre le app (public/, src/, bin/)
```

Il backend è **un'immagine sola**: `APP_MODULE` decide quali rotte esistono in
ciascun container. I tre frontend sono `frontend/` più una sovrapposizione per
app, così `scanner.js`, `pwa.js` e `style.css` non esistono in tre copie
destinate a divergere — è esattamente la duplicazione che aveva costretto a
correggere due volte lo stesso difetto sui codici articolo con punteggiatura
(`audit/audit-2026-08-06.md` §13), una volta per repository.

Il repository contiene **due applicazioni** che condividono immagine del
backend, operatori e buona parte del frontend: VENDITE
(`vendite.example.com`, porta 8182) e INVENTARIO
(`inventario.example.com`, porta 8186). Vedi
[INVENTARIO](#inventario--conteggio-di-magazzino).

## Prerequisiti di deploy

1. Un host Linux con Docker Engine e Docker Compose plugin.
2. Connettività verso `db.example.com` (diretta con TLS, oppure tramite
   mesh WireGuard già instaurata).
3. Un reverse proxy **esterno a Docker**, raggiungibile solo tramite un IP
   instradato dentro la mesh WireGuard. Il frontend pubblica la porta 8182
   vincolata a quell'indirizzo (`FRONTEND_BIND_IP` in `.env`), mai su
   `0.0.0.0`:

   ```yaml
   ports:
     - "${FRONTEND_BIND_IP}:${FRONTEND_BIND_PORT:-8182}:8182"
   ```

   Il reverse proxy inoltra le richieste (`proxy_pass`) a
   `FRONTEND_BIND_IP:FRONTEND_BIND_PORT`. Dominio suggerito:
   `vendite.example.com` (coerente con `prodotto.example.com` di
   PRODOTTO).

## Configurazione

```bash
cp .env.example .env
```

Valorizzare almeno: `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`.

### TLS verso il database (`DB_SSL`)

`DB_SSL=true` (default) cifra la connessione
con verifica del certificato server; `DB_SSL_CA` è opzionale (solo per CA
custom). `DB_SSL=false` solo se il traffico transita già dentro il tunnel
WireGuard.

## Migrazione indici legacy

`vendite` non ha alcuna chiave primaria né indice nello schema legacy, e
`merci.codice_EAN` non è indicizzato. `sql/001_add_indexes.sql` aggiunge due
indici **additivi e non distruttivi** (nessuna perdita/modifica di dati):

```bash
mysql -h db.example.com -u <utente> -p gestionale < sql/001_add_indexes.sql
```

Necessaria prima del primo deploy per prestazioni accettabili sul lookup
vendita-del-giorno (altrimenti full-scan su una tabella da centinaia di
migliaia di righe). La concorrenza in scrittura tra operatori è comunque
garantita a livello applicativo con un lock nominale MariaDB (`GET_LOCK`,
vedi `backend/src/Repository/VenditaRepository.php`), indipendentemente da
questi indici — `vendite` non ha un vincolo di unicità che l'app possa
sfruttare direttamente.

## Creazione operatori

Nessuna UI di gestione utenti: gli account si creano/aggiornano con uno
script CLI one-off, eseguito nel container backend già in esecuzione:

```bash
docker compose exec vendite_backend php bin/create-user.php operatore@example.com --nome="Nome Cognome"
```

La password viene chiesta due volte e non compare a schermo: **non va passata
come argomento**, finirebbe nella cronologia della shell e nello scrollback del
terminale. La forma posizionale `<email> <password> [nome]` continua a
funzionare per retrocompatibilità, ma avvisa.

- Upsert per email: rilanciare lo stesso comando su un'email esistente ne
  reimposta la password (è anche la procedura di reset, dato che non esiste
  recupero automatico) e ne riattiva l'account. Il nome viene conservato se non
  se ne passa uno nuovo.
- Le credenziali sono salvate in un file SQLite dedicato (`AUTH_SQLITE_PATH`,
  volume Docker `auth_data`), **separato dal database legacy**: non
  compaiono in nessuna tabella del gestionale.
- Password con hashing `password_hash()` (bcrypt/argon2i secondo la build
  PHP), mai in chiaro.

Il volume `auth_data` **non è incluso in alcun backup**, per scelta: contiene
solo le credenziali operatore e le chiavi di idempotenza recenti. Se andasse
perso, il ripristino è rilanciare `bin/create-user.php` per ogni operatore —
nessun dato del gestionale è coinvolto. Il database che va invece protetto è
quello legacy (`gestionale`, hosting esterno): verificare col fornitore
che esista un backup e con quale frequenza, perché **le scritture di questa
app non sono annullabili dall'applicazione**.

## Avvio (produzione)

```bash
docker compose build
docker compose up -d
docker compose ps
```

Verifiche rapide:

```bash
docker compose logs -f vendite_frontend
docker compose logs -f vendite_backend
curl http://${FRONTEND_BIND_IP}:8182/healthz    # VENDITE
curl http://${FRONTEND_BIND_IP}:8186/healthz    # INVENTARIO
curl http://${FRONTEND_BIND_IP}:8181/healthz    # PRODOTTO
```

Dopo il primo avvio, creare almeno un operatore (vedi sopra) prima di
distribuire l'app agli utenti finali: senza un account nessuno può superare
la schermata di login.

## Validazione locale (senza deploy)

```bash
docker compose config          # valida sintassi e interpolazione .env
docker compose build           # verifica che le immagini si costruiscano
docker run --rm -v "$PWD/backend:/app" -w /app php:8.3-cli-alpine \
    sh -c 'find src public bin -name "*.php" -print0 | xargs -0 -n1 php -l'
```

## API Contract

Tutte le rotte `/api/vendita*` richiedono una sessione autenticata (cookie
di sessione impostato da `/api/auth/login`); in assenza o scadenza
rispondono `401 UNAUTHORIZED`.

### Autenticazione

`POST /api/auth/login` — `{"email":"...", "password":"..."}` →
`{"success":true,"user":{"email":"...","nome":"..."}}` oppure
`401 INVALID_CREDENTIALS` (messaggio generico, nessuna distinzione tra email
inesistente e password errata).

`POST /api/auth/logout` — invalida la sessione corrente.

`GET /api/auth/me` — sessione attiva → dati utente; altrimenti `401`.
Usata dal frontend all'avvio per decidere se mostrare login o scanner.

### Registrazione vendita

`POST /api/vendita`

```json
{"type": "ean", "code": "8001234567890", "quantita": 1, "idempotency_key": "a1b2c3…"}
{"type": "qr", "fornitore": "DJE", "merce": "00031", "quantita": 3, "idempotency_key": "a1b2c3…"}
```

`idempotency_key` (8-64 caratteri `[A-Za-z0-9_-]`, una per scansione)
impedisce che un retry registri la vendita due volte — vedi
[Idempotenza delle scritture](#idempotenza-delle-scritture).

#### Formati QR accettati

Lo scanner (`frontend/js/scanner.js`, `classifyDecodedText`) riconosce due
codifiche, entrambe tradotte nello stesso payload `type: "qr"`:

| Formato | Esempio | Note |
|---|---|---|
| Compatto | `DJE:VWS5-EX5N` | Da preferire per le nuove etichette |
| URL | `www.example.com/QRCODE/?fornitore=DJE&merce=VWS5-EX5N` | Etichette già stampate |

Il formato compatto è molto più corto: quando i codici stanno nel set
alfanumerico QR (`0-9 A-Z - :`) il simbolo si stampa in modalità
alfanumerica anziché byte, e su un'etichetta da 17 mm servono 21×21 moduli
anziché 33×33 — moduli da 0,81 mm invece di 0,52 mm. È la differenza che
rende leggibili le etichette piccole, dove la fotocamera ha bisogno di 2-3
pixel per modulo. Sui codici legacy con punteggiatura o minuscole
(`8723.PET`, `0081_fba`) si ricade in modalità byte, ma la stringa resta
comunque molto più corta dell'URL e il guadagno rimane.

Il `':'` separa senza ambiguità: nel censimento dei caratteri realmente usati
dall'anagrafica (`audit/audit-2026-08-06.md` §13) non compare in nessuno dei
75.726 codici. Il riconoscimento è **strutturale**, non una whitelist di
caratteri — coerente con `ProductCodeNormalizer` lato server: parti non
vuote, entro `varchar(6)`/`varchar(15)`, senza caratteri di controllo. Un
pattern come `^[A-Za-z0-9-]+$` riscarterebbe il 6% del catalogo, cioè
esattamente il difetto corretto in §13.

Il ramo URL va mantenuto finché restano in circolazione etichette con il
vecchio formato.

`code` accetta **8, 12 o 13 cifre**. Le 12 cifre sono un **UPC-A**, il
formato americano: i lettori lo restituiscono così, mentre l'anagrafica lo
memorizza quasi sempre normalizzato a 13 con uno zero davanti. La conversione
è esatta (UPC-A → EAN-13 = stesso codice con `0` iniziale), non un'euristica,
e viene applicata sia sul client sia nel validatore. Poiché le due forme
convivono in anagrafica — 5.109 EAN-13 che iniziano per zero e 1.420 codici
memorizzati a 12 cifre, misurati il 12 agosto 2026 — la ricerca prova
**entrambe**; se appartenessero ad articoli diversi la risposta è
`MULTIPLE_PRODUCTS`, perché in quel caso il codice è davvero ambiguo. Gli **8
cifre** restano intoccati di proposito: un lettore restituisce in 8 cifre
anche gli UPC-E, che si sovrappongono agli EAN-8 legittimi (61 articoli), e
espanderli richiederebbe di sapere quale formato è stato letto.

`quantita` è **opzionale** (intero 1-99, default 1): una sola scansione può
registrare più pezzi dello stesso articolo. Un client che non lo invia
continua a registrarne uno per scansione. Il tetto a 99 non viene dal
gestionale ma dall'errore di battitura alla cassa: una vendita scritta non è
annullabile dall'app.

Risposta — vendita registrata (EAN valido o scansione diretta EAN):

```json
{
  "success": true,
  "action": "sale_registered",
  "product": {
    "fornitore": "DJE",
    "merce": "00031",
    "descrizione": "…",
    "prezzo_unitario": "12,34",
    "codice_ean": "8001234567890",
    "esistente": 40
  },
  "vendita": {
    "quantita": 1,
    "numero_oggi": 3,
    "importo_unitario": "12,34",
    "esistente": 40,
    "giacenza_esaurita": false
  }
}
```

Risposta — QR con `codice_EAN` assente/mal formato (**nessuna scrittura**,
il frontend mostra il pulsante "Inserisci EAN"):

```json
{
  "success": true,
  "action": "ean_required",
  "product": {"fornitore": "DJE", "merce": "00031", "descrizione": "…", "prezzo_unitario": "12,34", "codice_ean": null, "esistente": 40}
}
```

`POST /api/vendita/ean` — colma un `merci.codice_EAN` mancante e registra
immediatamente la vendita nella stessa operazione:

```json
{"fornitore": "DJE", "merce": "00031", "ean": "8001234567890", "quantita": 1, "idempotency_key": "a1b2c3…"}
```

Stessa forma di risposta di `action:"sale_registered"`. **Non** è una rotta di
modifica dell'anagrafica: se l'articolo ha già un EAN valido e diverso, la
richiesta viene rifiutata con `409 EAN_ALREADY_SET` (il vincolo è applicato
lato server, non solo nella UI) e la modifica va fatta dal gestionale. Ogni
aggiornamento effettivo finisce nel log applicativo con il valore precedente.

### Regole applicative (concordate col gestionale)

- `canale_fiscale` sempre `'IT'`. È il codice di giurisdizione fiscale usato
  in tutto il gestionale (`documentiEmessi` contiene anche `GB`, `FR`, `DE`,
  `ES`, `CZ` per i canali esteri): `IT` = vendita in negozio in Italia, ed è
  il valore usato al 100% da `corrispettivi` e `pagamenti`. In `vendite`
  esistono anche righe con `canale_fiscale` **vuoto**, scritte da un altro
  flusso a partire da novembre 2021: sono un'anomalia di quel flusso, non il
  canale corrente — verificato 2026-08-06, vedi `audit/audit-2026-08-06.md`.
- `vendite.codice` = `merci.codice_merce`, `vendite.fornitore` =
  `merci.codice_fornitore` (non l'EAN: la colonna `vendite.codice` è
  `varchar(13)`, più corta di `merci.codice_merce varchar(15)` — un
  `codice_merce` più lungo di 13 caratteri fa fallire la vendita con
  `INTERNAL_ERROR` invece di essere troncato silenziosamente).
- Vendita già registrata oggi per lo stesso fornitore/codice →
  `numero += quantita`, **`importo` resta il prezzo unitario fissato alla
  creazione della riga** (non risommato sugli incrementi successivi e **non**
  moltiplicato per la quantità: `numero` conta i pezzi, `importo` è il prezzo
  del singolo).
- Prezzo usato: `merci.prezzo_di_vendita` (prezzo negozio fisico).
- `merci.esistente` decrementa di `quantita` per vendita, ma **solo finché
  resta `> 0`**, fermandosi a zero se i pezzi venduti sono più di quelli a
  magazzino (`GREATEST(0, esistente - quantita)`) — anche quello scarto viene
  segnalato con `giacenza_esaurita`. Con giacenza già a zero o negativa la
  vendita **viene comunque registrata** (il pezzo è fisicamente sullo scaffale: è l'inventario a essere
  sbagliato, non la vendita) senza toccare `esistente`, e la risposta lo
  segnala con `vendita.giacenza_esaurita: true` — l'app lo mostra come avviso
  e il log applicativo lo riporta, così le righe di inventario da correggere
  restano rintracciabili. Stesso trattamento se una vendita concorrente
  azzera la giacenza a metà transazione (in quel caso `vendita.esistente` è
  `null`: il valore letto prima non è più attendibile). Se `esistente` è
  `NULL` (giacenza non tracciata per quell'articolo) non viene decrementata
  né segnalata.

Codici di errore: `INVALID_INPUT`(400), `UNAUTHORIZED`(401),
`INVALID_CREDENTIALS`(401), `PRODUCT_NOT_FOUND`(404), `MULTIPLE_PRODUCTS`(409),
`EAN_ALREADY_ASSIGNED`(409), `EAN_ALREADY_SET`(409),
`CODE_TOO_LONG`(409), `BUSY`(409), `REQUEST_IN_PROGRESS`(409),
`TOO_MANY_REQUESTS`(429), `DB_UNAVAILABLE`(503), `INTERNAL_ERROR`(500).

`CODE_TOO_LONG` riguarda i 31 articoli con `codice_merce` più lungo di 13
caratteri (`vendite.codice` è `varchar(13)`): non sono vendibili dall'app,
per non troncare silenziosamente il codice. `BUSY` è il timeout del lock
applicativo, `DB_UNAVAILABLE` il gestionale non raggiungibile: entrambi
transitori, la scansione si può ripetere.

## Logging e audit trail

Due canali distinti, con destinazioni diverse:

- **Log applicativo PHP** (`App\Logging\Logger`) in `/var/log/vendite/app.log`
  sull'host (`PHP_LOG_DIR` in `.env`), montato nel container. È un bind mount
  e non un volume Docker perché lo leggono anche logrotate e la jail fail2ban
  `vendite-login`, e fail2ban rifiuta di avviarsi in blocco se una jail non
  trova il proprio file — vedi `deploy/README.md`. Con
  `LOG_LEVEL=info` è anche l'**audit trail** del sistema: login riusciti e
  falliti con IP, vendite registrate con operatore/articolo/importo,
  modifiche a `merci.codice_EAN` **con il valore precedente** (che una volta
  sovrascritto non è più recuperabile da nessuna parte), richieste ripetute e
  articoli con righe vendita duplicate. Vi finiscono anche le scansioni
  **senza esito** — input rifiutato dal validatore, articolo non trovato,
  codice su più articoli — con il valore ricevuto: senza, un "Nessun articolo
  trovato" in negozio non lascia alcuna traccia di quale codice sia stato
  letto, ed è indiagnosticabile. Con `LOG_LEVEL=error` restano solo gli
  errori e non risulta più chi ha fatto cosa.

  ```bash
  tail -f /var/log/vendite/app.log
  ```

- **Log nginx**: *non* finiscono sul volume `nginx_logs`. Nell'immagine
  ufficiale `/var/log/nginx/access.log` e `error.log` sono symlink a
  `/dev/stdout` e `/dev/stderr`, quindi vanno al driver di logging Docker
  (json-file, 10 MB × 3 per `docker-compose.yml`):

  ```bash
  docker compose logs -f vendite_frontend
  ```

  Non serve logrotate per nginx: la rotazione la fa già Docker. Serve invece
  per il log applicativo PHP, che cresce senza limiti.

Rotazione e jail fail2ban si installano con `sudo bash deploy/install.sh`
(vedi `deploy/README.md`). Per riferimento, la regola logrotate installata:

```
/var/log/vendite/*.log
{
    daily
    rotate 30
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
}
```

`copytruncate` necessario perché i processi nei container scrivono con file
descriptor aperti sui file originali. `rotate 30` e non 14: essendo l'audit
trail delle vendite, conviene tenerne un mese.

## Aggiornamento della PWA

Incrementare `CACHE_VERSION` in `frontend/sw.js` e
`APP_VERSION` in `.env` ad ogni release, poi `docker compose build && docker
compose up -d`. Il nuovo Service Worker si installa in background;
l'operatore riceve una notifica in-app ("È disponibile una nuova versione").

**HTML, CSS e JS devono restare `Cache-Control: no-cache`** (rivalidazione a
ogni caricamento, vedi `docker/frontend/nginx.conf`) e il precarico del
Service Worker deve usare `cache: 'reload'`. I nomi dei file non sono
versionati: se l'HTML potesse restare in cache mentre il JS si aggiorna, il
dispositivo si troverebbe una `index.html` vecchia con un `app.js` nuovo, il
modulo fallirebbe cercando elementi che quella pagina non ha e **l'app
resterebbe vuota sotto l'header**. È successo il 12 agosto 2026 al rilascio
1.3.0: `location /` era l'unico blocco senza `Cache-Control`, quindi il
browser applicava la propria euristica sull'HTML.

## Guide d'uso

Le guide per il personale di negozio — una per app più una guida rapida
unica — non fanno parte di questa copia pubblica: sono documenti operativi,
scritti per un negozio specifico.
## INVENTARIO — conteggio di magazzino

Seconda applicazione servita dallo stesso `docker-compose.yml`, su
`inventario.example.com`. Stesso scanner, stessa anagrafica, stessi
operatori — ma invece di registrare una vendita **aggiunge una riga a un file
di testo**, e non scala la giacenza.

```
Internet → WireGuard → Reverse Proxy → nginx inventario (8186) → FastCGI → PHP-FPM → MariaDB (sola lettura + codice_EAN) + file su /var/lib/inventario/data
```

### Il file prodotto

Una riga per **ogni scansione**, non per ogni articolo: lo stesso codice può
comparire più volte, e il file ricalca la sequenza reale del conteggio.

```
<codice_EAN><TAB><numero><CRLF>
```

Esempio (`→` sta per il carattere TAB, invisibile nel file reale):

```
8001234567890→2
8001234567890→-1
4006381333931→5
```

- **Il codice è l'EAN così com'è in anagrafica**, non la sua forma
  normalizzata a 13 cifre: 1.420 articoli conservano un UPC-A a 12 cifre, e
  per quelli una riga con lo zero davanti non troverebbe corrispondenza al
  momento di rileggere il file dal gestionale.
- **Una correzione è una riga con numero negativo**, non la cancellazione di
  una riga precedente. Il file resta in sola aggiunta e non perde la traccia
  di ciò che è successo; l'app offre il pulsante "Annulla" subito dopo ogni
  conteggio.
- In scrittura il separatore è sempre un TAB vero e il fine riga sempre CRLF;
  in lettura si accettano anche spazi al posto del TAB e LF al posto di CRLF,
  perché un file riaperto in un editor torna facilmente indietro con l'uno o
  l'altro sostituito.
- Ogni scrittura è **una sola `fwrite` sotto `flock(LOCK_EX)`**, in append:
  due operatori sullo stesso file non possono sovrascriversi, e
  un'interruzione non può danneggiare le righe già scritte. Una scrittura
  parziale (disco pieno) viene segnalata all'operatore — *"il pezzo NON è
  stato contato"* — invece di lasciare una riga tronca.

I file vivono su `INVENTARIO_DATA_DIR` (bind mount dell'host, default
`/var/lib/inventario/data`, proprietario uid 10001) e si scaricano
direttamente dall'app.

### Cosa scrive, e cosa non può scrivere

L'unica scrittura sul gestionale è l'assegnazione di un **codice EAN
mancante**, identica a quella di VENDITE. È essenziale: l'EAN è la prima
colonna del file, e senza di esso la riga sarebbe priva della sola chiave che
il gestionale sa rileggere.

Quel confine **dovrebbe non dipendere dal codice PHP**: l'obiettivo è un
utente MariaDB dedicato con `SELECT` sull'anagrafica e `UPDATE` sulla **sola
colonna `codice_EAN`** (privilegio di colonna, vedi
`sql/002_utente_inventario.sql`), contro cui nemmeno un bug potrebbe toccare
`merci.esistente` o la tabella `vendite`.

**Attivo dal 29 agosto 2026.** Lo script va fatto eseguire all'amministratore
di `db.example.com`: l'utenza applicativa `app_generale` ha `ALL
PRIVILEGES` su `gestionale` e nient'altro — niente `CREATE USER`
(privilegio globale), niente `GRANT OPTION`.

Controprova eseguita sull'utenza reale:

| prova | esito |
|---|---|
| `SELECT` su `merci` | ✅ |
| `UPDATE merci SET esistente …` | 🚫 `ERROR 1143 … denied for column 'esistente'` |
| `SELECT * FROM vendite` | 🚫 `ERROR 1142 … denied for table vendite` |
| `UPDATE merci SET codice_EAN …` | ✅ |

Il codice fa comunque la sua parte — `InventarioService` non chiama mai
`decrementEsistente` né `VenditaRepository`, e questo backend non espone
nemmeno le rotte `/api/vendita*` (`APP_MODULE`) — ma non è più l'unica
barriera.

### Tracciabilità

Il file ha due colonne e non dice né chi ha contato né quando. Il **chi** e il
**quando** stanno in `/var/log/inventario/app.log`, una riga `INFO` per ogni
scansione con operatore, file, EAN, quantità, totale risultante e la giacenza
del gestionale in quel momento — che è il termine di paragone che il file non
conserva.

### Che cosa condivide con VENDITE, e che cosa no

| | condiviso | separato |
|---|---|---|
| Immagine backend | ✅ stessa, `APP_MODULE` sceglie le rotte | |
| Operatori (`auth_data`) | ✅ creati una volta sola | |
| Blocklist fail2ban | ✅ un ban vale su entrambe | |
| `scanner.js`, `pwa.js`, `auth.js`, `style.css` | ✅ | |
| Credenziali MariaDB | | ✅ utente con permessi ridotti |
| Rete Docker | | ✅ `internal_inventario` |
| Log applicativo | | ✅ `/var/log/inventario` |
| Porta, icone, colore, manifest, service worker | | ✅ |

Gli operatori condivisi hanno una conseguenza da tenere presente: **chi accede
a VENDITE accede anche a INVENTARIO**, e quindi può assegnare un EAN da lì.
Per restringerlo servirebbero una colonna in `users` e un controllo al login.

### Frontend a sovrapposizione

`docker/inventario-frontend/Dockerfile` fa due `COPY`: prima `frontend/`
(base condivisa), poi `frontend-inventario/` che sovrascrive ciò che è
specifico (`index.html`, `manifest.json`, `sw.js`, `offline.html`,
`js/app.js`, icone) e aggiunge il resto (`js/inventario.js`,
`css/inventario.css`). Così `scanner.js`, `pwa.js`, `auth.js`, `style.css` e
la libreria html5-qrcode non esistono in due copie destinate a divergere.

**L'ordine dei due `COPY` è il contratto**: invertirlo servirebbe la PWA delle
vendite su `inventario.example.com`.

Icone e `theme_color` sono diversi di proposito (blu con elenco spuntato
contro verde con codice a barre): le due PWA si installano fianco a fianco
sulla stessa schermata home e si usano con l'articolo in mano — scansionare in
quella sbagliata significherebbe registrare una vendita mai avvenuta. Entrambe
le serie di icone escono da `tools/genera-icone.py`.

### API

Tutte le rotte richiedono una sessione autenticata; il file di lavoro sta in
**sessione**, non nel corpo di ogni richiesta, così riaprendo l'app a metà
inventario si riprende da dove si era rimasti.

| metodo | rotta | descrizione |
|---|---|---|
| `GET` | `/api/inventario/file` | elenco dei file con righe, pezzi e data, più quello attivo |
| `POST` | `/api/inventario/file` | `{"nome":"…","crea":true\|false}` — crea o riprende, e lo rende attivo |
| `GET` | `/api/inventario/file/<nome>/download` | scarica il file (`text/plain`, `Content-Disposition: attachment`) |
| `POST` | `/api/inventario/scan` | come `/api/vendita`, ma conta; `quantita` può essere negativa |
| `POST` | `/api/inventario/scan/ean` | come `/api/vendita/ean`: assegna l'EAN mancante e poi conta |

Il nome del file passa da una whitelist che **non ammette il punto**
(`[A-Za-z0-9][A-Za-z0-9_-]{0,59}`), così la sequenza `..` non è nemmeno
esprimibile; l'estensione `.txt` la aggiunge il repository, non il client.

Codici di errore propri: `NO_FILE_SELECTED` (409), `FILE_NOT_FOUND` (404),
`FILE_EXISTS` (409), `WRITE_FAILED` (503).

### Messa in esercizio

1. Credenziali MariaDB. Due possibilità, entrambe previste da `.env`:
   - **utente dedicato** (preferibile): far eseguire
     `sql/002_utente_inventario.sql` all'amministratore di
     `db.example.com`, indicandogli la password scelta, e riportarla in
     `INVENTARIO_DB_PASSWORD`;
   - **subito, con le credenziali di VENDITE**: copiare `DB_USERNAME` e
     `DB_PASSWORD` in `INVENTARIO_DB_USERNAME`/`INVENTARIO_DB_PASSWORD`.
     L'app funziona in modo identico; si passa all'utente dedicato dopo,
     cambiando due righe e riavviando `inventario_backend`.

   Con un utente inesistente login ed elenco file funzionano lo stesso (non
   toccano MariaDB) ma ogni scansione risponde 503: uno stato a metà,
   fuorviante. Meglio scegliere consapevolmente una delle due.
2. Valorizzare il resto della sezione INVENTARIO in `.env`.
3. `sudo bash deploy/install.sh` — crea `/var/log/inventario` e
   `/var/lib/inventario/data` con proprietario uid 10001, installa il
   logrotate e aggiorna la jail fail2ban.
4. `docker compose build && docker compose up -d`
5. Aggiungere sul reverse proxy il vhost `inventario.example.com` →
   `10.10.0.4:8186`: il file pronto è `docs/inventario.conf`, gemello di
   `docs/vendite.conf`. Verificare che il certificato di
   `www.example.com` copra anche questo nome (il file spiega come).
6. `curl http://10.10.0.4:8186/healthz`

Gli operatori sono già quelli di VENDITE: non serve crearne di nuovi.

## PRODOTTO — scheda articolo, pubblica

Consultazione della scheda di un articolo scansionando EAN o QR. Nasce come
progetto separato (`PRODOTTO`), confluito qui il 30 agosto 2026 con la sua
storia git.

### Perché è diversa dalle altre due

Non ha login, e la può usare un cliente. Ne discende tutto il resto:

| | VENDITE / INVENTARIO | PRODOTTO |
|---|---|---|
| autenticazione | sessione operatore | nessuna |
| volume `auth_data` | montato | **non montato** |
| rotte `/api/auth/*` | esistono | **non registrate** (`APP_MODULE`) |
| rete Docker | `internal` / `internal_inventario` | `internal_prodotto` |
| blocklist fail2ban | inclusa | no: senza login non ci sono login falliti |
| limiti per IP | 120 req/min | 60 req/min **e** 5 connessioni contemporanee |

Il backend esce dal modulo PRODOTTO **prima** che venga costruito qualunque
riferimento allo store delle credenziali: non è ordine estetico, è ciò che
rende vero "l'app pubblica non ha modo di leggere le password degli
operatori".

### API

`POST /api/product` — unica rotta. Corpo `{"type":"ean","code":"…"}` oppure
`{"type":"qr","fornitore":"…","merce":"…"}`, risposta
`{"success":true,"message":"","product":{…}}`.

Il campo `message` vuoto fa parte del contratto storico: le PWA già installate
sui telefoni lo leggono, e toglierlo per pulizia le romperebbe finché non
aggiornano il Service Worker.

La scheda unisce nove tabelle legacy (`merci`, `extmerci`, `tipoMerce`,
`classificazioneArticoli`, `fornitori`, `produttori`, `materiali`,
`condizione`, `aliquotaiva`) — e nessun'altra. Il progetto da cui proviene ne mappava
ventitré in configurazione, comprese `clienti`, `ordini_web`, `tessere` e
`coupons`, che non ha mai interrogato: le altre quattordici sono state
lasciate indietro nella fusione, perché facevano sembrare l'applicazione in
rapporto con i dati dei clienti quando non lo è.

### L'utenza di sola lettura, attiva dal 30 agosto 2026

PRODOTTO si connette con `prodotto_app`, che ha `SELECT` sulle nove
tabelle della scheda e **nessun altro permesso**, e che esiste solo
sull'indirizzo WireGuard `10.10.0.4` — non ha, e non ha mai avuto, un accesso
da Internet (`sql/004_utenze_wireguard.sql`).

Controprova eseguita sull'utenza reale:

| tentativo | esito |
|---|---|
| `SELECT` sulla scheda articolo | ✅ 75.872 articoli |
| `SELECT * FROM vendite` | 🚫 `ERROR 1142` |
| `UPDATE merci SET esistente …` | 🚫 `ERROR 1142` |
| `UPDATE merci SET codice_EAN …` | 🚫 `ERROR 1142` |
| `SELECT * FROM clienti` | 🚫 `ERROR 1142` |
| `SELECT * FROM ordini_web` | 🚫 `ERROR 1142` |

Fino a quella data si collegava con `app_generale`, che ha `ALL PRIVILEGES`
sull'intero schema: un endpoint pubblico e non autenticato con permesso di
scrittura su tutto il gestionale.

### Il payload non passa da `ProductPayload`

`App\Service\ProductPayload` serve VENDITE e INVENTARIO, che mostrano
l'articolo per far confermare una scrittura. PRODOTTO mostra immagine, ditta e
descrizione commerciale, che alle altre due non servono. Sono due schede
diverse, non la stessa con campi in più: unirle avrebbe prodotto
un'astrazione da pagare ad ogni modifica.

## Note di sicurezza

- Login email/password obbligatorio per tutte le rotte `/api/vendita*`;
  sessione cookie httpOnly + Secure + SameSite=Strict, scadenza per
  inattività configurabile (`SESSION_LIFETIME_SECONDS`, default 8h).
- Le credenziali operatore vivono in uno store SQLite **separato** dal DB
  legacy condiviso col gestionale (vedi [Creazione operatori](#creazione-operatori)).
- **L'applicazione è raggiungibile da Internet** su
  `https://vendite.example.com`: WireGuard protegge la tratta reverse
  proxy → applicazione, **non** l'accesso degli utenti finali. L'unica
  barriera per chi arriva dal web è il login, quindi:
  - la porta 8182 resta pubblicata solo sull'IP WireGuard, mai su `0.0.0.0`;
  - `/api/auth/login` è protetto da rate limit (10 tentativi/minuto per IP,
    `limit_req` in `docker/frontend/nginx.conf`), e il tempo di risposta è
    uniforme fra email esistenti e inesistenti (nessuna enumerazione degli
    account);
  - l'IP reale del client viene ricostruito da `X-Forwarded-For`
    (`set_real_ip_from` per l'indirizzo WireGuard del proxy). Perché il
    limite sia davvero per-IP, il reverse proxy deve **sovrascrivere**
    l'header con `$remote_addr` e non appendere con
    `$proxy_add_x_forwarded_for` (vedi `docs/vendite.conf`);
  - scegliere password lunghe: non c'è blocco dell'account dopo N
    tentativi, solo il rate limit.
- `.env` reale **non** va versionato (già in `.gitignore`); versionare solo
  `.env.example`.
- CORS non necessario: frontend e API condividono la stessa origin.
- Prepared statement ovunque (sia verso MariaDB che verso SQLite); nessuna
  interpolazione di input utente nelle query.
- Gli header di sicurezza (`security-headers.conf`) vanno **reinclusi in ogni
  `location`** che dichiara un proprio `add_header`: nginx non li eredita dal
  livello superiore in quel caso. Aggiungendo un `location`, ricordarsi la
  `include`.

## Idempotenza delle scritture

Ogni richiesta a `/api/vendita` e `/api/vendita/ean` porta un
`idempotency_key` generato dal client per singola scansione. Il backend lo
registra nello store SQLite locale prima di scrivere e vi associa l'esito:
una richiesta ripetuta con la stessa chiave **non** registra una seconda
vendita, restituisce la risposta originale.

Serve perché il negozio lavora su rete mobile: se la risposta si perde dopo
il commit, senza chiave un secondo tentativo raddoppierebbe vendita e
decremento di giacenza, e l'app non ha modo di annullare. Per questo il
pulsante «Riprova» del frontend rispedisce *la stessa* richiesta con *la
stessa* chiave, mentre riscansionare il prodotto ne genera una nuova.

Casi particolari:

- chiave prenotata ma senza esito (processo interrotto a metà) → `409
  REQUEST_IN_PROGRESS`: fallire è preferibile a rischiare una vendita doppia,
  l'esito reale si verifica sul gestionale;
- errore applicativo noto (prodotto inesistente, codice troppo lungo, EAN già
  assegnato, gestionale irraggiungibile) → la chiave viene liberata, perché è
  certo che nulla sia stato scritto;
- il campo è **opzionale**: un dispositivo con il JavaScript vecchio in cache
  continua a funzionare, e ogni scrittura senza chiave lascia un `WARNING`
  nel log applicativo. Quando quel warning sparisce dai log, la chiave può
  essere resa obbligatoria (`IdempotencyKeyValidator`).

## Test automatici

```bash
docker run --rm -v "$PWD/backend:/app" -w /app -u "$(id -u):$(id -g)" \
    -e COMPOSER_HOME=/tmp/composer composer:2 composer install
docker run --rm -v "$PWD/backend:/app" -w /app -u "$(id -u):$(id -g)" \
    php:8.3-cli-alpine php vendor/bin/phpunit
```

Coprono le regole di vendita (`SaleServiceTest`), quelle di conteggio
(`InventarioServiceTest`), il formato del file di inventario prodotto —
verificato byte per byte, TAB e CRLF compresi — insieme alla concorrenza e ai
tentativi di risalita di directory (`InventarioFileRepositoryTest`), la
deduplicazione (`IdempotencyStoreTest`), i validatori di input
(`ValidationTest`, `InventarioValidationTest`, `ProdottoValidationTest`) e la
costruzione della scheda articolo (`ProductControllerTest`: articolo senza
immagine, giacenza non tracciata, codice ambiguo, e la verifica che un input
non valido **non apra alcuna connessione** al gestionale).

Non richiedono MariaDB: i repository sono sostituiti da doppi in memoria
(`MerciRepositoryInterface`, `VenditaRepositoryInterface`,
`InventarioFileRepositoryInterface`, `ProductRepositoryInterface`) — con l'eccezione voluta di
`InventarioFileRepositoryTest`, che lavora su file veri in una directory
temporanea, perché è esattamente il formato su disco ciò che deve essere
garantito. `PHPUnit` resta fuori dall'immagine di produzione (`--no-dev` +
`.dockerignore`).

**Attenzione**: non lanciare `docker compose up` da questa directory per
provare modifiche — `container_name` è fisso e ricreerebbe i container di
produzione. Per un test isolato, buildare le immagini con `docker build` e
avviarle con `docker run` su una rete dedicata e nomi diversi.
