#!/usr/bin/python3
"""Copia diaria del portal PAC (VM2). La ejecuta el usuario pac desde cron.

Guarda en /backups/AAAA-MM-DD_HHMMSS/:
  pacdb.sql.gz   volcado de la base de datos (mariadb-dump desde el contenedor)
  portal.tar.gz  código publicado, scripts SQL, certificado TLS y Quadlet
  ipa-full.tar   copia completa de FreeIPA, generada en VM1 por la cuenta copias
  SHA256SUMS     sumas de los tres ficheros

La copia se escribe en una carpeta .parcial y solo se renombra si todo ha ido
bien. Se conservan las 7 últimas copias correctas. El resultado se registra en
el journal (journalctl -t pac-copia) y se envía por correo a sistemas@pac.internal.
"""
import datetime
import fcntl
import gzip
import hashlib
import os
import shutil
import smtplib
import subprocess
import syslog
import tarfile
import tempfile
import time
from email.message import EmailMessage
from pathlib import Path

DESTINO = Path("/backups")
CONSERVAR = 7
HOME = Path.home()
PORTAL = ["pac/web/html", "pac/db/init", "pac/tls", ".config/containers/systemd"]   # relativos a $HOME
VOLCADO = ["podman", "exec", "pac-db", "sh", "-c",
           # La clave por entorno y no con -p: en la línea de órdenes se vería con ps en VM2
           'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb-dump -u root --single-transaction --databases pacdb']
IPA = ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=10", "-o", "ServerAliveInterval=30",
       "-i", str(HOME / ".ssh/copias_core"), "copias@core.pac.internal", "pac-ipa-backup"]
CORREO_A = "sistemas@pac.internal"
CORREO_DE = "Copias PAC <copias@pac.internal>"
SMTP = ("localhost", 25)


def registrar(texto: str) -> None:
    syslog.syslog(texto)


def ejecutar_a_fichero(orden: list[str], fichero: Path, comprimir: bool = False) -> None:
    """Ejecuta la orden y guarda su salida estándar en el fichero. Falla si la orden falla."""
    abrir = gzip.open if comprimir else open
    # stderr a un fichero temporal
    with abrir(fichero, "wb") as salida, tempfile.TemporaryFile() as err:
        p = subprocess.Popen(orden, stdout=subprocess.PIPE, stderr=err)
        shutil.copyfileobj(p.stdout, salida)
        p.wait()
        err.seek(0)
        error = err.read().decode(errors="replace").strip()
        if p.returncode != 0:
            raise RuntimeError(f"{orden[0]} terminó con código {p.returncode}: {error[-500:]}")
    if error:
        registrar(f"{orden[0]}: {error[-500:]}")


def sha256(fichero: Path) -> str:
    h = hashlib.sha256()
    with open(fichero, "rb") as f:
        for bloque in iter(lambda: f.read(1 << 20), b""):
            h.update(bloque)
    return h.hexdigest()


def comprobar(carpeta: Path) -> None:
    """Lee cada fichero entero: un fichero truncado o dañado hace fallar la copia."""
    with gzip.open(carpeta / "pacdb.sql.gz", "rt", encoding="utf-8", errors="replace") as f:
        ultima = ""
        for linea in f:
            if linea.strip():
                ultima = linea
    if not ultima.startswith("-- Dump completed"):
        raise RuntimeError("el volcado de pacdb está incompleto")
    for nombre in ("portal.tar.gz", "ipa-full.tar"):
        with tarfile.open(carpeta / nombre) as t:
            if not t.getmembers():
                raise RuntimeError(f"{nombre} está vacío")


def hacer_copia(carpeta: Path) -> dict[str, float]:
    tiempos = {}

    t = time.monotonic()
    ejecutar_a_fichero(VOLCADO, carpeta / "pacdb.sql.gz", comprimir=True)
    tiempos["pacdb"] = time.monotonic() - t

    t = time.monotonic()
    with tarfile.open(carpeta / "portal.tar.gz", "w:gz") as tar:
        for ruta in PORTAL:
            tar.add(HOME / ruta, arcname=ruta)
    tiempos["portal"] = time.monotonic() - t

    t = time.monotonic()
    ejecutar_a_fichero(IPA, carpeta / "ipa-full.tar")
    tiempos["ipa"] = time.monotonic() - t

    comprobar(carpeta)
    nombres = ["pacdb.sql.gz", "portal.tar.gz", "ipa-full.tar"]
    (carpeta / "SHA256SUMS").write_text("".join(f"{sha256(carpeta / n)}  {n}\n" for n in nombres))
    return tiempos


def copias_correctas() -> list[Path]:
    # Solo carpetas con nombre de fecha completo: las .parcial no cuentan
    return sorted(p for p in DESTINO.iterdir() if p.is_dir() and len(p.name) == 17 and p.name[10] == "_")


def aplicar_retencion() -> list[str]:
    borradas = []
    for vieja in copias_correctas()[:-CONSERVAR]:
        shutil.rmtree(vieja)
        borradas.append(vieja.name)
    return borradas


def tamano(p: Path) -> str:
    b = sum(f.stat().st_size for f in p.rglob("*") if f.is_file()) if p.is_dir() else p.stat().st_size
    for unidad in ("B", "KB", "MB", "GB"):
        if b < 1024:
            return f"{b:.0f} {unidad}" if unidad == "B" else f"{b:.1f} {unidad}"
        b /= 1024
    return f"{b:.1f} TB"


def enviar_correo(asunto: str, cuerpo: str) -> None:
    m = EmailMessage()
    m["From"] = CORREO_DE
    m["To"] = CORREO_A
    m["Subject"] = asunto
    m.set_content(cuerpo)
    with smtplib.SMTP(*SMTP, timeout=30) as s:
        s.send_message(m)


def main() -> int:
    syslog.openlog("pac-copia")
    # cron no define XDG_RUNTIME_DIR, que necesita podman en modo rootless
    os.environ.setdefault("XDG_RUNTIME_DIR", f"/run/user/{os.getuid()}")

    with open(DESTINO / ".bloqueo", "w") as bloqueo:
        try:
            fcntl.flock(bloqueo, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            registrar("ERROR: ya hay una copia en curso")
            return 1

        for resto in DESTINO.glob("*.parcial"):     # restos de una ejecución interrumpida
            shutil.rmtree(resto)

        nombre = datetime.datetime.now().strftime("%Y-%m-%d_%H%M%S")
        parcial = DESTINO / f"{nombre}.parcial"
        parcial.mkdir(mode=0o700)
        inicio = time.monotonic()
        registrar(f"Inicio de la copia {nombre}")

        try:
            tiempos = hacer_copia(parcial)
            final = DESTINO / nombre
            parcial.rename(final)
        except Exception as e:
            shutil.rmtree(parcial, ignore_errors=True)
            registrar(f"ERROR en la copia {nombre}: {e}")
            cuerpo = (f"La copia {nombre} ha fallado y no se ha guardado.\n\n"
                      f"Error: {e}\n\n"
                      f"Copias correctas disponibles: {len(copias_correctas())}\n"
                      f"Detalle: journalctl -t pac-copia\n")
            enviar_correo(f"[PAC copias] ERROR {nombre}", cuerpo)
            return 1

        # La copia ya está guardada: un fallo al borrar las antiguas no la invalida
        try:
            borradas = aplicar_retencion()
            error_retencion = None
        except Exception as e:
            borradas = []
            error_retencion = e
            registrar(f"ERROR en la retención tras la copia {nombre}: {e}")

        total = time.monotonic() - inicio
        libre = shutil.disk_usage(DESTINO)
        conservadas = copias_correctas()
        lineas = [f"La copia {nombre} se ha completado en {total:.0f} s.", ""]
        for fichero, clave in (("pacdb.sql.gz", "pacdb"), ("portal.tar.gz", "portal"), ("ipa-full.tar", "ipa")):
            lineas.append(f"  {fichero:<14} {tamano(final / fichero):>10}   {tiempos[clave]:.0f} s")
        lineas += ["",
                   f"Copias conservadas ({len(conservadas)} de {CONSERVAR}): "
                   + ", ".join(p.name for p in conservadas),
                   f"Copias borradas por retención: {', '.join(borradas) or 'ninguna'}",
                   f"Espacio libre en {DESTINO}: {libre.free / 2**30:.1f} GB de {libre.total / 2**30:.1f} GB"]
        registrar(f"Copia {nombre} correcta en {total:.0f} s ({tamano(final)})")
        if error_retencion:
            lineas += ["", "AVISO: la copia es correcta, pero no se han podido borrar todas las copias antiguas.",
                       f"Error: {error_retencion}", "Revisa el espacio y los permisos de /backups."]
            enviar_correo(f"[PAC copias] OK {nombre}, ERROR en la retención", "\n".join(lineas) + "\n")
            return 1
        enviar_correo(f"[PAC copias] OK {nombre}", "\n".join(lineas) + "\n")
        return 0


if __name__ == "__main__":
    raise SystemExit(main())
