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

Este repositorio no contiene contraseñas, claves ni certificados: la contraseña de la base de datos es un secreto de Podman y el certificado del portal lo emite la CA de FreeIPA.
