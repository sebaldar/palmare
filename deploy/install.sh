#!/usr/bin/env bash
#
# Installa sull'host le integrazioni di sistema di VENDITE e INVENTARIO:
#   - directory di stato (log applicativi, blocklist, file di inventario)
#   - rotazione dei log applicativi PHP (logrotate)
#   - jail fail2ban sui login falliti, con ban a livello nginx, unica per le
#     due applicazioni che hanno un login (VENDITE e INVENTARIO, che
#     condividono l'archivio delle credenziali). PRODOTTO non ha login e non
#     è sorvegliato: la sua difesa sono i limiti per IP di nginx.
#
# Richiede root. Idempotente: rilanciarlo aggiorna i file e ricarica i servizi.
#
#   sudo bash deploy/install.sh
#
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BLOCKLIST_DIR="${BLOCKLIST_DIR:-/var/lib/vendite/blocklist}"
PHP_LOG_DIR="${PHP_LOG_DIR:-/var/log/vendite}"
LOGFILE="$PHP_LOG_DIR/app.log"
INVENTARIO_LOG_DIR="${INVENTARIO_LOG_DIR:-/var/log/inventario}"
INVENTARIO_LOGFILE="$INVENTARIO_LOG_DIR/app.log"
INVENTARIO_DATA_DIR="${INVENTARIO_DATA_DIR:-/var/lib/inventario/data}"
PRODOTTO_LOG_DIR="${PRODOTTO_LOG_DIR:-/var/log/prodotto}"
PRODOTTO_LOGFILE="$PRODOTTO_LOG_DIR/app.log"
# uid/gid di "appuser" nel container backend (docker/backend/Dockerfile).
APP_UID=10001
VECCHIO_VOLUME=/var/lib/docker/volumes/vendite_php_logs/_data/app.log

if [[ "$(id -u)" -ne 0 ]]; then
    echo "Serve root: sudo bash deploy/install.sh" >&2
    exit 1
fi

echo "==> Directory del log applicativo"
# Creata PRIMA di toccare fail2ban, e con il file già esistente: fail2ban
# rifiuta di avviarsi in blocco — portandosi dietro anche la jail sshd — se
# una qualsiasi jail non trova il proprio file di log. Qui il file esiste
# sempre, anche a Docker fermo o al primo avvio dopo un riavvio della
# macchina.
install -d -m 755 -o "$APP_UID" -g "$APP_UID" "$PHP_LOG_DIR"
if [[ ! -f "$LOGFILE" ]]; then
    # Migra il contenuto dal vecchio volume Docker, se presente.
    if [[ -f "$VECCHIO_VOLUME" ]]; then
        cp -a "$VECCHIO_VOLUME" "$LOGFILE"
        echo "    storico recuperato dal volume php_logs"
    else
        touch "$LOGFILE"
    fi
fi
chown "$APP_UID:$APP_UID" "$LOGFILE"
chmod 644 "$LOGFILE"
echo "    $LOGFILE"

echo "==> Directory del log applicativo di INVENTARIO"
# Stesse ragioni di quella di VENDITE: la jail fail2ban ha ora due logpath e
# rifiuta di avviarsi — portandosi dietro sshd — se anche uno solo dei due
# file manca. Il file dev'essere creato QUI, prima di toccare fail2ban.
install -d -m 755 -o "$APP_UID" -g "$APP_UID" "$INVENTARIO_LOG_DIR"
if [[ ! -f "$INVENTARIO_LOGFILE" ]]; then
    touch "$INVENTARIO_LOGFILE"
fi
chown "$APP_UID:$APP_UID" "$INVENTARIO_LOGFILE"
chmod 644 "$INVENTARIO_LOGFILE"
echo "    $INVENTARIO_LOGFILE"

echo "==> Directory del log applicativo di PRODOTTO"
# A differenza degli altri due questo log NON è sorvegliato da fail2ban:
# l'applicazione non ha login, quindi non ci sono login falliti da contare.
# La directory serve comunque, perché il container ha il filesystem in sola
# lettura e senza bind mount scrivibile il backend non riuscirebbe a scrivere
# nulla — ed è l'unica traccia di cosa viene chiesto a un'applicazione
# raggiungibile da chiunque.
install -d -m 755 -o "$APP_UID" -g "$APP_UID" "$PRODOTTO_LOG_DIR"
if [[ ! -f "$PRODOTTO_LOGFILE" ]]; then
    touch "$PRODOTTO_LOGFILE"
fi
chown "$APP_UID:$APP_UID" "$PRODOTTO_LOGFILE"
chmod 644 "$PRODOTTO_LOGFILE"
echo "    $PRODOTTO_LOGFILE"

echo "==> Directory dei file di inventario"
# Il prodotto del lavoro: una riga per scansione, <codice_EAN><TAB><numero>.
# Deve appartenere a uid 10001 (appuser nel container backend), che è l'unico
# processo che ci scrive. Il container ha il filesystem in sola lettura: se
# questa directory non è scrivibile, ogni scansione fallisce con un messaggio
# esplicito ("il pezzo NON è stato contato") e nulla va perso — ma
# l'inventario non parte.
install -d -m 755 -o "$APP_UID" -g "$APP_UID" "$INVENTARIO_DATA_DIR"
echo "    $INVENTARIO_DATA_DIR"

echo "==> Directory della blocklist"
install -d -m 755 "$BLOCKLIST_DIR"
touch "$BLOCKLIST_DIR/fail2ban.conf"
chmod 644 "$BLOCKLIST_DIR/fail2ban.conf"
echo "    $BLOCKLIST_DIR"

echo "==> logrotate"
install -m 644 "$DIR/logrotate/vendite" /etc/logrotate.d/vendite
install -m 644 "$DIR/logrotate/inventario" /etc/logrotate.d/inventario
install -m 644 "$DIR/logrotate/prodotto" /etc/logrotate.d/prodotto
# -d = simulazione: non ruota nulla, verifica solo che la sintassi regga.
for conf in vendite inventario prodotto; do
    if logrotate -d "/etc/logrotate.d/$conf" >/dev/null 2>&1; then
        echo "    /etc/logrotate.d/$conf (sintassi valida)"
    else
        echo "    ERRORE nella configurazione logrotate ($conf):" >&2
        logrotate -d "/etc/logrotate.d/$conf" >&2 || true
        exit 1
    fi
done

echo "==> fail2ban"
install -m 644 "$DIR/fail2ban/filter.d/vendite-login.conf" /etc/fail2ban/filter.d/vendite-login.conf
install -m 644 "$DIR/fail2ban/action.d/vendite-nginx-deny.conf" /etc/fail2ban/action.d/vendite-nginx-deny.conf
install -m 644 "$DIR/fail2ban/jail.d/vendite.local" /etc/fail2ban/jail.d/vendite.local

echo "    verifica del filtro sui log reali:"
for log in "$LOGFILE" "$INVENTARIO_LOGFILE"; do
    echo "      $log"
    fail2ban-regex "$log" /etc/fail2ban/filter.d/vendite-login.conf 2>&1 \
        | grep -E '^Lines:' | sed 's/^/        /'
done

# Mai "systemctl reload": il reload di fail2ban passa da fail2ban-client, che
# in caso di risposta anomala esce con 255 e fa considerare l'unità fallita a
# systemd, che la ferma — portandosi dietro anche la jail sshd. È esattamente
# come si è rotto il servizio la prima volta (2026-08-06 18:30).
# Prima del riavvio si rimuove un eventuale socket orfano di un arresto
# sporco: se resta lì, il server nuovo muore subito dopo "Server ready".
if ! systemctl is-active --quiet fail2ban; then
    rm -f /var/run/fail2ban/fail2ban.sock /var/run/fail2ban/fail2ban.pid
fi

systemctl restart fail2ban || true
sleep 3

if ! systemctl is-active --quiet fail2ban; then
    # Rete di sicurezza: fail2ban giù significa anche jail sshd giù, cioè
    # SSH senza protezione. Si torna indietro da soli invece di lasciare la
    # macchina scoperta in attesa di un intervento manuale.
    echo >&2
    echo "    fail2ban NON è ripartito. Ultime righe del suo log:" >&2
    tail -20 /var/log/fail2ban.log >&2 || true
    echo >&2
    echo "    Rimuovo la jail e riavvio, per non lasciare sshd scoperto." >&2
    rm -f /etc/fail2ban/jail.d/vendite.local
    systemctl restart fail2ban || true
    systemctl is-active fail2ban >&2 || true
    exit 1
fi

echo
echo "==> Stato"
fail2ban-client status vendite-login

cat <<'NOTE'

Fatto. Promemoria operativi:

  fail2ban-client status vendite-login          stato e IP bloccati
  fail2ban-client unban <ip>                    sblocca un indirizzo
  fail2ban-client set vendite-login banip <ip>  blocca a mano

Il ban agisce su nginx, non sul firewall: a livello di rete ogni richiesta
arriva dal reverse proxy (10.10.0.1) e mai dall'IP reale del client, quindi
un blocco via nftables non avrebbe effetto. Gli indirizzi bloccati finiscono
in /var/lib/vendite/blocklist/fail2ban.conf, che ENTRAMBI i container
(vendite_frontend e inventario_frontend) includono in sola lettura e
rileggono ad ogni SIGHUP: un ban vale su tutte e due le applicazioni.

Rete WireGuard e IP di casa sono in ignoreip: non ci si può auto-bloccare.
NOTE
