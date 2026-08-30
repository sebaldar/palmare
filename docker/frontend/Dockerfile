# syntax=docker/dockerfile:1
FROM nginx:1.27-alpine

# Il container gira interamente come utente non-root "nginx" (già presente
# nell'immagine ufficiale). Porta 8182 > 1024: nessun privilegio necessario.
RUN mkdir -p /var/cache/nginx /var/run /var/log/nginx \
    && chown -R nginx:nginx /var/cache/nginx /var/run /var/log/nginx /usr/share/nginx/html

COPY docker/frontend/nginx.conf /etc/nginx/nginx.conf
COPY docker/frontend/security-headers.conf /etc/nginx/security-headers.conf

# Rimuove la pagina di default dell'immagine base prima di copiare la PWA.
RUN rm -rf /usr/share/nginx/html/*
COPY --chown=nginx:nginx frontend/ /usr/share/nginx/html/

EXPOSE 8182

USER nginx

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD wget --no-verbose --tries=1 --spider http://127.0.0.1:8182/healthz || exit 1

CMD ["nginx", "-g", "daemon off;"]
