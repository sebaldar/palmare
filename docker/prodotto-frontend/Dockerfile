# syntax=docker/dockerfile:1
FROM nginx:1.27-alpine

# Il container gira interamente come utente non-root "nginx" (già presente
# nell'immagine ufficiale). Porta 8181 > 1024: nessun privilegio necessario.
RUN mkdir -p /var/cache/nginx /var/run /var/log/nginx \
    && chown -R nginx:nginx /var/cache/nginx /var/run /var/log/nginx /usr/share/nginx/html

COPY docker/prodotto-frontend/nginx.conf /etc/nginx/nginx.conf
# Copia dedicata degli header: la sola differenza è la img-src, che qui deve
# autorizzare le foto degli articoli da immagini.example.com (vedi il file).
COPY docker/prodotto-frontend/security-headers.conf /etc/nginx/security-headers.conf

# Rimuove la pagina di default dell'immagine base prima di copiare la PWA.
RUN rm -rf /usr/share/nginx/html/*

# --- Sovrapposizione, in due COPY ---------------------------------------------
# Prima il frontend di VENDITE, che fa da base condivisa: scanner.js, pwa.js,
# style.css e la libreria html5-qrcode vendorizzata sono gli stessi file per
# tutte e tre le app — la duplicazione di scanner.js fra i due repository
# separati è ciò che ha costretto a correggere due volte lo stesso difetto sui
# codici articolo con punteggiatura (audit 2026-08-06 §13).
#
# Poi frontend-prodotto/, che SOVRASCRIVE ciò che è specifico (index.html,
# manifest.json, sw.js, offline.html, js/app.js, icone) e aggiunge il resto
# (css/prodotto.css).
#
# NB: auth.js finisce comunque nell'immagine perché fa parte della base, ma
# nessuno lo importa: PRODOTTO non ha login, e il backend non espone alcuna
# rotta /api/auth (vedi backend/public/index.php).
#
# L'ordine è il contratto: invertirlo servirebbe la PWA delle vendite su
# prodotto.example.com.
COPY --chown=nginx:nginx frontend/ /usr/share/nginx/html/
COPY --chown=nginx:nginx frontend-prodotto/ /usr/share/nginx/html/

EXPOSE 8181

USER nginx

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD wget --no-verbose --tries=1 --spider http://127.0.0.1:8181/healthz || exit 1

CMD ["nginx", "-g", "daemon off;"]
