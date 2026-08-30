#!/usr/bin/env bash
# Avvisa quando le app non raggiungono più il gestionale.
#
#   5 * * * * /opt/palmare/deploy/check-gestionale.sh >> "/var/lib/palmare/monitor/alert.log" 2>&1
#
# Perché serve. Dal 30 agosto 2026 tutte e tre le applicazioni raggiungono
# MariaDB attraverso il tunnel WireGuard (DB_HOST=10.10.0.2), e le utenze di
# INVENTARIO e PRODOTTO esistono SOLO su quell'indirizzo: se wg0 cade non hanno
# alcuna strada alternativa. La cassa ce l'ha, ma va saputo quando serve. Senza
# questo controllo il primo a scoprirlo è l'operatore con l'articolo in mano.
#
# Non verifica "wg0 è su" ma "l'app riesce a parlare col gestionale", che è la
# cosa che conta: intercetta anche il DB fermo, una rotta cambiata, un
# privilegio revocato o un container morto. Ogni sonda gira DENTRO il container
# dell'applicazione, con la sua configurazione e le sue credenziali, quindi
# misura esattamente ciò che l'app vive.
#
# Silenzioso quando va tutto bene: un log vuoto è un log sano.
#
# Per provarlo senza mandare posta a nessuno:  NO_MAIL=1 ./check-gestionale.sh
# Serve: azzerare ALERT_EMAIL non basta, perché lo script ricade sul valore nel
# .env — e provando questo script il 30 agosto 2026 è partito un avviso vero.
set -uo pipefail

REPO_DIR="$(cd "$(dirname "$0")/.." && pwd)"
STATE_DIR="${STATE_DIR:-/var/lib/palmare/monitor}"
ALERT_THROTTLE_HOURS="${ALERT_THROTTLE_HOURS:-6}"

STATE="$STATE_DIR/.alert-state"
# Aggiornato a ogni esecuzione, sana o no. Senza, un alert.log silenzioso è
# indistinguibile da un controllo che non gira più — cioè dallo stesso guasto
# che questo script esiste per intercettare, un livello più in su.
#   ls -l "$STATE_DIR/.last-check"
HEARTBEAT="$STATE_DIR/.last-check"

mkdir -p "$STATE_DIR" 2>/dev/null || true
touch "$HEARTBEAT" 2>/dev/null || true

ALERT_EMAIL="${ALERT_EMAIL:-}"
if [ -z "$ALERT_EMAIL" ] && [ -f "$REPO_DIR/.env" ]; then
    ALERT_EMAIL="$(sed -n 's/^ALERT_EMAIL=//p' "$REPO_DIR/.env" | tail -1 | tr -d '\042\047')"
fi

PROBLEMI=""
nota() { PROBLEMI="${PROBLEMI}- $1"$'\n'; }

# --- 1. Il tunnel esiste? -----------------------------------------------------
# Diagnosi separata dal resto: distingue "tunnel giù" da "database giù", che
# richiedono interventi diversi e persone diverse.
if ! ip -brief addr show wg0 2>/dev/null | grep -q '10\.10\.0\.4'; then
    nota "L'interfaccia WireGuard wg0 non è attiva o non ha l'indirizzo 10.10.0.4.
  Con il tunnel giù INVENTARIO e PRODOTTO si fermano e non hanno alternative.
  La cassa si rimette in piedi con la procedura in $REPO_DIR/.env (cerca
  \"SE IL TUNNEL WIREGUARD CADE\")."
fi

# --- 2. Ogni app riesce a parlare col gestionale? -----------------------------
for servizio in vendite inventario prodotto; do
    container="${servizio}_backend"

    if ! docker ps --filter "name=^${container}$" --filter "status=running" --format '{{.Names}}' \
         | grep -q "$container"; then
        nota "Il container $container non è in esecuzione."
        continue
    fi

    # La sonda usa Connection::fromConfig, cioè lo stesso identico percorso
    # dell'applicazione: se passa questa, passa anche una scansione.
    esito="$(docker exec "$container" php -r '
        require "/var/www/html/vendor/autoload.php";
        $c = App\Config\Config::fromEnvFile("/var/www/html/.env");
        try {
            $pdo = App\Database\Connection::fromConfig($c);
            $pdo->query("SELECT 1");
            echo "OK";
        } catch (Throwable $e) {
            echo "KO: ", $e->getPrevious()?->getMessage() ?? $e->getMessage();
        }' 2>&1)"

    if [ "$esito" != "OK" ]; then
        nota "$servizio non raggiunge il gestionale — $esito"
    fi
done

# --- Esito --------------------------------------------------------------------
invia_mail() {
    if [ -n "${NO_MAIL:-}" ]; then
        echo "$(date -Is) (NO_MAIL: email NON inviata) oggetto: $1"
        return 0
    fi

    # PUNTO DA ADATTARE ALLA PROPRIA INSTALLAZIONE.
    #
    # Qui non c'è una scelta buona per tutti: dipende da cosa avete già. Le tre
    # applicazioni sono PHP puro e non hanno un mailer, e installare un MTA
    # sull'host per tre righe di avviso è sproporzionato. Nell'installazione da
    # cui questo codice proviene la mail parte riusando la configurazione SMTP
    # di un'altra applicazione già presente sulla stessa macchina.
    #
    # Alternative ragionevoli, in ordine di semplicità:
    #   - mail / sendmail, se sull'host un MTA c'è già;
    #   - una chiamata a un servizio di notifica (ntfy, Telegram, webhook);
    #   - la API di un servizio di posta transazionale.
    #
    # Qualunque sia la scelta, deve restituire 0 se l'avviso è partito e
    # diverso da 0 altrimenti: chi chiama lo verifica e, se fallisce, lo scrive
    # nel log invece di dare per buono un avviso che nessuno ha ricevuto.
    #
    #   $1 = oggetto   $2 = corpo   $ALERT_EMAIL = destinatario
    #
    # Esempio con un MTA locale:
    #   printf '%s' "$2" | mail -s "$1" "$ALERT_EMAIL"

    echo "$(date -Is) ATTENZIONE: canale di notifica non configurato." >&2
    echo "$(date -Is) Avviso NON recapitato: $1" >&2
    return 1
}

if [ -z "$PROBLEMI" ]; then
    # Rientrato dopo un guasto: si dice una volta, poi si torna in silenzio.
    if [ -f "$STATE" ]; then
        rm -f "$STATE"
        echo "$(date -Is) RIENTRATO — le tre app raggiungono di nuovo il gestionale"
        [ -n "$ALERT_EMAIL" ] && invia_mail "PALMARE: rientrato" \
"Le tre applicazioni raggiungono di nuovo il gestionale attraverso WireGuard.

Server: $(hostname)
" || true
    fi
    exit 0
fi

echo "$(date -Is) ALLARME"
printf '%s' "$PROBLEMI"

if [ -z "$ALERT_EMAIL" ]; then
    echo "$(date -Is) ERRORE: ALERT_EMAIL non impostata (ambiente o .env) — nessuno viene avvisato"
    exit 1
fi

# Un messaggio per finestra di guasto, non uno per ogni controllo.
if [ -f "$STATE" ]; then
    TRASCORSE=$(( ( $(date +%s) - $(date -r "$STATE" +%s) ) / 3600 ))
    if [ "$TRASCORSE" -lt "$ALERT_THROTTLE_HOURS" ]; then
        echo "$(date -Is) (email non inviata: già avvisato $TRASCORSE ore fa)"
        exit 1
    fi
fi

if invia_mail "PALMARE: ATTENZIONE, gestionale non raggiungibile" \
"Controllo automatico delle app da telefono di Palmare — problemi rilevati:

$PROBLEMI
Server: $(hostname)

Cosa controllare:
  ip -brief addr show wg0                     il tunnel è attivo?
  ping -c2 10.10.0.2                          il server del gestionale risponde?
  cd $REPO_DIR && docker compose ps           i sei container sono healthy?
  tail -20 /var/log/vendite/app.log

Se il tunnel non torna in tempi utili, la cassa si rimette in piedi con la
procedura descritta in $REPO_DIR/.env (cerca \"SE IL TUNNEL WIREGUARD CADE\").
Inventario e scheda articolo non hanno alternative: attendono il tunnel.

Questo messaggio si ripete al massimo ogni $ALERT_THROTTLE_HOURS ore finché il problema resta.
"; then
    echo "$(date -Is) email inviata a $ALERT_EMAIL"
    touch "$STATE" 2>/dev/null || echo "$(date -Is) NOTA: $STATE non scrivibile, l'email si ripeterà"
else
    echo "$(date -Is) ERRORE: invio dell'avviso fallito (canale di notifica configurato?)"
fi

exit 1
