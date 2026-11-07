#!/bin/bash
# Despliega el portal PAC en VM2 desde el repositorio de GitHub.
# Lo ejecuta el usuario pac: descarga la última versión de main, copia
# portal/ al directorio que pac-web monta en solo lectura (/var/www/html)
# e instala en ~/bin el script de copias que ejecuta cron.
# No hace falta reiniciar el contenedor: Apache lee el código del montaje.
set -euo pipefail

REPO="$HOME/pac/repo"
ORIGEN="$REPO/portal/"
DESTINO="$HOME/pac/web/html/"

if [[ "$(id -un)" != "pac" ]]; then
    echo "ERROR: ejecutar como pac (sudo machinectl shell pac@)" >&2
    exit 1
fi

git -C "$REPO" pull --ff-only --quiet

# Sin public/ el despliegue dejaría el portal vacío: rsync --delete
# borraría el contenido actual. Se aborta antes de tocar nada.
if [[ ! -d "${ORIGEN}public" ]]; then
    echo "ERROR: ${ORIGEN}public no existe; no se despliega nada" >&2
    exit 1
fi

rsync -a --delete --itemize-changes "$ORIGEN" "$DESTINO"

# cron ejecuta la copia instalada, no la del clon
install -v -D -m 755 "$REPO/infra/vm2-app/bin/pac-copia.py" "$HOME/bin/pac-copia.py"
echo "Desplegado: $(git -C "$REPO" log -1 --format='%h %s (%ci)')"
