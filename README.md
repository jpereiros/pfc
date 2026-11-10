# Portal de Asistencias Centralizado (PAC)

Proyecto fin de ciclo ASIR. Portal interno de gestión de vacaciones y ausencias: autenticación con FreeIPA (LDAPS), aplicación PHP sobre Apache y MariaDB en contenedores Podman sin privilegios, notificaciones por correo con Postfix y copias de seguridad automatizadas en Python.

## Estructura

| Carpeta | Contenido |
| - | - |
| `portal/` | Código del portal. Solo `public/` se publica en la web |
| `db/` | Scripts de inicialización de la base de datos `pacdb` |
| `infra/vm1-core/` | Script y regla de sudo de la copia de FreeIPA en VM1 |
| `infra/vm2-app/` | Imagen web, unidades Quadlet y systemd, y scripts de VM2 (despliegue, certificado TLS y copias de seguridad) |
| `infra/anfitrion/` | Panel de control del laboratorio (Windows): arranque y parada ordenados de las VMs con VirtualBox |

## Laboratorio

| Máquina | Nombre | IP | Función |
| - | - | - | - |
| VM1 | `core.pac.internal` | `192.168.50.10` | FreeIPA: LDAP, Kerberos, DNS, CA y NTP |
| VM2 | `app.pac.internal` | `192.168.50.20` | Portal (Podman), Postfix y Dovecot |
| VM3 | `cliente.pac.internal` | `192.168.50.30` | Puesto de usuario |

## Requisitos

| Componente | Versión |
| - | - |
| Sistema operativo | Rocky Linux 10.1 |
| Identidad, DNS y CA | FreeIPA 4.13 |
| Contenedores | Podman 5.8 con Quadlet, sin privilegios |
| Imagen web | `php:8.3-apache`, con las extensiones `ldap`, `pdo_mysql` y `xsl` y PHPMailer 7.1.1 |
| Base de datos | `mariadb:11.4` |
| Correo | Postfix 3.8 y Dovecot 2.3, en VM2 fuera de los contenedores |
| Copias | Python 3, solo biblioteca estándar |

## Despliegue

Resumen del orden. Cada paso, con sus comprobaciones, está documentado en la memoria del proyecto.

1. **VM1.** FreeIPA con DNS integrado; grupos `pac-gestion` y `pac-usuarios`; alias DNS `portal` y `correo` hacia `app`; servicios `HTTP/portal.pac.internal` e `imap/correo.pac.internal`, delegados en `app.pac.internal`.
2. **VM2, como administrador.** Unión al dominio (`ipa-client-install`); usuario local `pac` con *linger*; redirecciones de firewalld 80→8080 y 443→8443 en la zona `internal`.
3. **Certificado del portal.** `infra/vm2-app/bin/deploy-pac-tls.sh` en `/usr/local/bin`, con la etiqueta SELinux `certmonger_unconfined_exec_t`, y petición con `ipa-getcert request … -C /usr/local/bin/deploy-pac-tls.sh`.
4. **VM2, como `pac`** (`sudo machinectl shell pac@`):
   - Secretos de Podman `pac_db_root` y `pac_db_app`.
   - Scripts de `db/` en `~/pac/db/init` **antes del primer arranque**: MariaDB solo los ejecuta con el volumen vacío.
   - Imagen: `podman build -t pac-web:latest infra/vm2-app/imagen-web`.
   - `infra/vm2-app/quadlet/` en `~/.config/containers/systemd/` y `infra/vm2-app/systemd/` en `~/.config/systemd/user/`; después `systemctl --user daemon-reload`, `systemctl --user start pac-pod` y `systemctl --user enable --now pac-web-tls.path`.
5. **Portal.** Clon de este repositorio en `~/pac/repo` con una clave de despliegue de solo lectura, y `infra/vm2-app/bin/desplegar-portal.sh`.
6. **Copias.** En VM1, `infra/vm1-core/pac-ipa-backup` en `/usr/local/sbin` y `sudoers-pac-copias` en `/etc/sudoers.d/pac-copias`, para la cuenta local `copias`. En VM2, entrada en el crontab de `pac`: `30 2 * * * $HOME/bin/pac-copia.py`.

### Cambios en el portal

El código no se edita en el servidor. Los cambios se suben a este repositorio y en VM2, como `pac`:

```bash
~/pac/repo/infra/vm2-app/bin/desplegar-portal.sh
```

El script descarga la última versión (`git pull --ff-only`), publica `portal/` con `rsync --delete` e instala el script de copias en `~/bin`. No hace falta reiniciar el contenedor.

## Pruebas

Se ejecutan dentro del contenedor web, en una transacción que se deshace al terminar, así que no modifican datos:

```bash
podman exec pac-web php /var/www/html/pruebas/reglas.php     # reglas de solicitudes, saldo y arrastre
podman exec pac-web php /var/www/html/pruebas/informes.php   # validación XSD de los informes
```

`pruebas/` está fuera de `public/`: no se puede pedir desde el navegador.

## Seguridad

Este repositorio no contiene contraseñas, claves ni certificados: la contraseña de la base de datos es un secreto de Podman y el certificado del portal lo emite la CA de FreeIPA.
