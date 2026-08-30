#!/bin/sh
# Healthcheck del processo PHP-FPM: interroga l'endpoint "ping" interno del
# pool (definito in www.conf) via FastCGI, senza passare da nginx.
set -eu

RESPONSE="$(SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET \
    cgi-fcgi -bind -connect 127.0.0.1:9000)"

echo "$RESPONSE" | grep -q "pong"
