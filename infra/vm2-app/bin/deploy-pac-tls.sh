#!/bin/bash
# Despliega el certificado de portal.pac.internal para el usuario pac.
# Lo ejecuta certmonger tras cada emisión o renovación (-C).
# El reinicio de pac-web lo hace el systemd del usuario pac
# (pac-web-tls.path), que vigila el fichero del certificado.
set -euo pipefail

DEST_DIR=/home/pac/pac/tls

install -d -o pac -g pac -m 700 "$DEST_DIR"
# Primero la clave y la CA; el certificado al final, porque su cambio
# dispara el reinicio del contenedor web
install -o pac -g pac -m 600 /etc/pki/tls/private/portal.key "$DEST_DIR/pac-web.key"
install -o pac -g pac -m 644 /etc/ipa/ca.crt                 "$DEST_DIR/ca.crt"
install -o pac -g pac -m 644 /etc/pki/tls/certs/portal.crt   "$DEST_DIR/pac-web.crt"

logger -t deploy-pac-tls "Certificado de portal.pac.internal desplegado en $DEST_DIR"
