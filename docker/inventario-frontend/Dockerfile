# syntax=docker/dockerfile:1
FROM nginx:1.27-alpine

# Il container gira interamente come utente non-root "nginx" (già presente
# nell'immagine ufficiale). Porta 8186 > 1024: nessun privilegio necessario.
RUN mkdir -p /var/cache/nginx /var/run /var/log/nginx \
    && chown -R nginx:nginx /var/cache/nginx /var/run /var/log/nginx /usr/share/nginx/html

COPY docker/inventario-frontend/nginx.conf /etc/nginx/nginx.conf
# Stessi header di sicurezza di VENDITE: stessa CSP interamente self-hosted,
# stesso permesso fotocamera. Non c'è motivo di averne due copie.
COPY docker/frontend/security-headers.conf /etc/nginx/security-headers.conf

# Rimuove la pagina di default dell'immagine base prima di copiare la PWA.
RUN rm -rf /usr/share/nginx/html/*

# --- Sovrapposizione, in due COPY ---------------------------------------------
# Prima il frontend di VENDITE, che qui fa da base condivisa: scanner.js,
# pwa.js, auth.js, style.css e la libreria html5-qrcode vendorizzata sono gli
# stessi file, non due copie destinate a divergere.
#
# Poi frontend-inventario/, che SOVRASCRIVE ciò che è specifico di questa app
# (index.html, manifest.json, sw.js, offline.html, js/app.js, icone) e
# aggiunge il resto (js/inventario.js, css/inventario.css).
#
# L'ordine è il contratto: invertirlo servirebbe la PWA delle vendite su
# inventario.example.com. Chi tocca questo file lo tenga presente.
COPY --chown=nginx:nginx frontend/ /usr/share/nginx/html/
COPY --chown=nginx:nginx frontend-inventario/ /usr/share/nginx/html/

EXPOSE 8186

USER nginx

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD wget --no-verbose --tries=1 --spider http://127.0.0.1:8186/healthz || exit 1

CMD ["nginx", "-g", "daemon off;"]
