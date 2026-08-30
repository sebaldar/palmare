# Integrazioni di sistema (host)

Le configurazioni che vivono fuori da Docker, sull'host che esegue lo stack.
Sono versionate qui per poterle rileggere, correggere e reinstallare senza
doverle ricostruire a memoria.

Valgono per **entrambe** le applicazioni, VENDITE e INVENTARIO.

```bash
sudo bash deploy/install.sh
```

Idempotente: rilanciarlo aggiorna i file e ricarica i servizi. Verifica da
solo la sintassi di logrotate e prova il filtro fail2ban sul log reale.

## Directory di stato

`install.sh` crea, con proprietario uid 10001 (`appuser` nei container
backend):

| percorso | contenuto |
|---|---|
| `/var/log/vendite/app.log` | audit trail di VENDITE |
| `/var/log/inventario/app.log` | audit trail di INVENTARIO |
| `/var/lib/inventario/data/` | i file di inventario prodotti dall'app |
| `/var/lib/vendite/blocklist/` | blocklist fail2ban, condivisa dai due nginx |

I due file di log devono esistere **prima** che fail2ban riparta: la jail li
elenca entrambi e rifiuta di avviarsi in blocco — portandosi dietro anche la
jail sshd — se uno solo dei due manca.

## logrotate — `logrotate/vendite`, `logrotate/inventario`

Ruotano `/var/log/vendite/*.log` e `/var/log/inventario/*.log`, cioè i log
applicativi PHP. Servono da quando `LOG_LEVEL=info`: quei file sono l'audit
trail delle due applicazioni e crescono senza limiti.

Per INVENTARIO l'audit trail pesa più che altrove: il file di inventario ha
due sole colonne (EAN e numero) e non dice né chi ha contato né quando —
quelle righe di log sono l'unico posto in cui risalirci.

Non ruota i log di nginx, che **non passano da un volume**: nell'immagine
ufficiale `access.log` ed `error.log` sono symlink a `/dev/stdout` e
`/dev/stderr`, quindi finiscono nel driver json-file di Docker, che ruota già
per conto suo (`max-size: 10m`, `max-file: 3` in `docker-compose.yml`).

`copytruncate` è necessario perché sia PHP-FPM sia fail2ban tengono il file
aperto: mantenendo l'inode, entrambi continuano a scriverlo e a seguirlo.

## Controllo del gestionale — `check-gestionale.sh`

Dal 30 agosto 2026 tutte e tre le applicazioni raggiungono MariaDB attraverso
il tunnel WireGuard, e **le utenze di INVENTARIO e PRODOTTO esistono solo su
quell'indirizzo**: se `wg0` cade non hanno alcuna strada alternativa. Senza un
controllo, il primo ad accorgersene è l'operatore con l'articolo in mano.

Installato nel crontab dell'utente `sergio`, come gli altri controlli sull'host:

```
5 * * * * .../PALMARE/deploy/check-gestionale.sh >> /var/lib/palmare/monitor/alert.log 2>&1
```

**Non verifica "wg0 è attiva" ma "l'app parla col gestionale"**, che è la cosa
che conta: intercetta anche il database fermo, una rotta cambiata, un
privilegio revocato o un container morto. Ogni sonda gira **dentro il container
dell'applicazione**, con la sua configurazione e le sue credenziali, quindi
misura esattamente ciò che l'app vive — non un'approssimazione fatta da fuori.

| stato | comportamento |
|---|---|
| tutto sano | silenzioso, esce con 0. Un log vuoto è un log sano |
| guasto | scrive nel log e manda un'email, **al massimo una ogni 6 ore** finché dura |
| rientro | un solo messaggio "rientrato", poi torna in silenzio |

`~/palmare-monitor/.last-check` viene toccato a **ogni** esecuzione, sana o no:
senza, un `alert.log` silenzioso sarebbe indistinguibile da un controllo che
non gira più — cioè dallo stesso guasto che questo script esiste per
intercettare, un livello più in su.

```bash
ls -l ~/palmare-monitor/.last-check     # il controllo sta girando?
tail ~/palmare-monitor/alert.log        # cos'è successo
NO_MAIL=1 deploy/check-gestionale.sh    # provarlo senza mandare posta
```

⚠️ **`NO_MAIL=1` è l'unico modo di provarlo a vuoto.** Azzerare `ALERT_EMAIL`
non basta: lo script ricade sul valore nel `.env`. Provandolo il 30 agosto 2026
è partito un avviso vero per questo motivo.

⚠️ **Il canale di notifica va scelto e configurato**: la funzione `invia_mail`
in `check-gestionale.sh` è volutamente un punto di estensione vuoto, che
fallisce rumorosamente finché non viene riempita. Le tre applicazioni sono PHP
puro e non hanno un mailer, e installare un MTA sull'host per tre righe di
avviso è sproporzionato: le vie praticabili sono `mail`/`sendmail` se un MTA
c'è già, un servizio di notifica (ntfy, Telegram, webhook), oppure la API di un
servizio di posta transazionale. Il destinatario è `ALERT_EMAIL` nel `.env`.

⚠️ **Un controllo che non sa avvisare non è un controllo.** Provarlo davvero,
una volta, staccando qualcosa e verificando che l'avviso arrivi: è lo stesso
motivo per cui esiste il file di battito.

E il limite di fondo, che nessun controllo sull'host può superare: **se cade la
macchina, non avvisa nessuno.**

## fail2ban — jail `vendite-login`

Seconda barriera oltre al rate limit di nginx: quello rallenta un attacco a
forza bruta, questa lo interrompe bloccando l'indirizzo per un'ora dopo 10
tentativi falliti in 10 minuti.

**Una sola jail per le due applicazioni**, con due `logpath`. Non due jail: i
due backend condividono l'archivio delle credenziali (volume `auth_data`),
quindi chi tenta password a raffica su una delle due sta attaccando lo stesso
archivio, e il conteggio dei tentativi dev'essere unico — altrimenti
alternando i due domini si raddoppiano i tentativi concessi prima del ban.
Per la stessa ragione la blocklist è una sola, montata in sola lettura in
entrambi i container nginx, e l'azione di ban manda il SIGHUP a tutti e due.

| file | ruolo |
|---|---|
| `fail2ban/filter.d/vendite-login.conf` | riconosce le righe `WARNING: Login fallito … "ip":"…"` nel log applicativo |
| `fail2ban/action.d/vendite-nginx-deny.conf` | scrive `deny <ip>;` nella blocklist e ricarica nginx |
| `fail2ban/jail.d/vendite.local` | soglie, log da seguire, indirizzi mai bloccabili |

### Perché il log sta su `/var/log/vendite` e non su un volume Docker

Lezione imparata sul campo, il 2026-08-06: **fail2ban rifiuta di avviarsi in
blocco se una qualsiasi jail non trova il proprio file di log**, e con lui
cade tutto — jail `sshd` compresa, lasciando SSH senza protezione. Non è un
avviso: è `Failed during configuration: Have not found any log file` seguito
da un'uscita con codice 255. I glob non aiutano, un pattern che non trova
nulla dà lo stesso errore.

Perciò il log applicativo non vive più su un volume Docker ma su un bind
mount di `/var/log/vendite` (`PHP_LOG_DIR` in `.env`), directory che
`install.sh` crea con proprietario uid 10001 — l'utente del container — e in
cui tocca `app.log` **prima** di riavviare fail2ban. Il file esiste quindi
sempre, anche a Docker fermo o al primo avvio dopo un riavvio della macchina.

Come ulteriore rete di sicurezza, `install.sh` verifica che fail2ban sia
davvero ripartito: se non lo è, stampa il suo log, rimuove la jail di VENDITE
e riavvia il servizio, per non lasciare `sshd` scoperto in attesa di un
intervento manuale.

### Nomi vietati nelle chiavi `[Init]`

Seconda lezione della stessa serata: la chiave che contiene il comando di
reload di nginx si chiama `nginx_reload` e **non** `reload`. Se una chiave di
`[Init]` coincide con un attributo invocabile dell'oggetto azione, fail2ban la
*esegue* invece di assegnarla: la risposta al client resta vuota e l'intero
server muore con

```
Command ['server-stream', [...]] has failed.
Received JSONDecodeError('Expecting value: line 1 column 1 (char 0)')
```

portandosi dietro tutte le altre jail, `sshd` compresa. Il messaggio non
nomina né la chiave né la jail: la causa è stata isolata per bisezione,
avviando un server fail2ban di prova con una configurazione copiata e un
database scrivibile. Nel dubbio, prefissare le chiavi personalizzate.

### Perché il ban non passa dal firewall

È il punto meno ovvio di tutta la configurazione. L'applicazione è
raggiungibile solo attraverso il reverse proxy, che si connette dalla mesh
WireGuard: **a livello di rete ogni richiesta arriva da `10.10.0.1`**, mai
dall'indirizzo reale del client. Un ban con nftables o iptables su questa
macchina o non avrebbe alcun effetto, o — se applicato all'indirizzo del
proxy — taglierebbe fuori l'intera applicazione per tutti.

L'unico componente che conosce l'IP vero è nginx, che lo ricostruisce da
`X-Forwarded-For` (`set_real_ip_from` in `docker/frontend/nginx.conf`). E il
modulo `realip` riscrive `$remote_addr` nella fase POST_READ, cioè **prima**
del controllo di accesso: quindi una direttiva `deny` confronta davvero
l'indirizzo del client e non quello del proxy.

Da qui il meccanismo: fail2ban scrive `deny <ip>;` in
`/var/lib/vendite/blocklist/fail2ban.conf` (percorso configurabile con
`BLOCKLIST_DIR` in `.env`), il container lo monta in sola lettura e lo include
con `include /etc/nginx/blocklist/*.conf;`, e il reload è un `SIGHUP` al
processo principale — non serve eseguire nulla dentro il container, che ha il
filesystem in sola lettura.

L'`include` usa una wildcard di proposito: se la directory è vuota nginx parte
lo stesso.

### Soglie, e perché non più aggressive

`maxretry = 10` in `findtime = 10m` sembra permissivo, ma l'app ha **un solo
operatore** e sbagliare la password alla cassa non deve tradursi in un'ora di
blocco in orario di negozio. Dieci errori in dieci minuti non sono una
battitura sbagliata; e per chi attacca il tetto è comunque immediato, visto
che nginx già limita a 10 login al minuto.

`ignoreip` comprende la rete WireGuard e l'IP di casa: non ci si può
auto-escludere dall'applicazione.

### Comandi utili

```bash
fail2ban-client status vendite-login          # stato e IP bloccati
fail2ban-client unban <ip>                    # sblocca
fail2ban-client set vendite-login banip <ip>  # blocca a mano
cat /var/lib/vendite/blocklist/fail2ban.conf  # blocklist vista da nginx
```
