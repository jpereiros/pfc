"""
Panel de control - PAC
═══════════════════════════════════════
Arranca, detiene y monitoriza el laboratorio PAC en VirtualBox.

Arranque : VM1 (FreeIPA) -> VM2 (Aplicación) -> VM3 (Cliente)
           Cada VM espera a sus servicios antes de arrancar la siguiente.
Apagado  : VM3 -> VM2 -> VM1, con apagado ordenado (ACPI).

Requisitos: Python 3.8+ y VirtualBox. Sin dependencias externas.
Uso       : abrir con doble clic.
"""
import tkinter as tk
from tkinter import ttk, scrolledtext, messagebox, filedialog
from concurrent.futures import ThreadPoolExecutor
import http.client
import subprocess
import threading
import queue
import shutil
import socket
import ssl
import time
import os
import re
import sys

from datetime import datetime

# ═════════════════════════════ CONFIGURACIÓN ═════════════════════════════
# Orden de arranque (el apagado se hace en orden inverso).
# "puertos"   : deben responder para considerar lista la VM.
# "opcionales": solo se vigilan; si no responden no bloquean ni degradan la VM.
PORTAL = "portal"            # comprobación HTTPS real, no solo el puerto
MAQUINAS = [
    {"id": "VM1", "desc": "FreeIPA",    "modo": "headless", "ip": "192.168.50.10",
     "puertos": {22: "SSH", 53: "DNS", 88: "Kerberos", 636: "LDAPS", 443: "Consola web"}},
    {"id": "VM2", "desc": "Aplicación", "modo": "headless", "ip": "192.168.50.20",
     "puertos": {22: "SSH", 443: "HTTPS", PORTAL: "Portal"},
     "opcionales": {993: "IMAPS"}},
    {"id": "VM3", "desc": "Cliente",    "modo": "gui",      "ip": "192.168.50.30",
     "puertos": {22: "SSH"}},
]
CLIENTE = "VM3"              # la que se omite con «Sin cliente»

TIMEOUT_ARRANQUE  = 600      # s máximos por VM hasta que respondan todos sus puertos
TIMEOUT_APAGADO   = 300      # s máximos por VM para el apagado ordenado (ACPI)
SONDEO            = 5        # s entre comprobaciones
TIMEOUT_PUERTO    = 1.0      # s de espera por cada intento de conexión TCP
INTERVALO_MONITOR = 5        # s entre refrescos automáticos del panel
ESPERA_ENTER      = 45       # s sin SSH antes de enviar Enter a la VM
REINTENTO_ENTER   = 30       # s entre envíos de Enter

HOST_PORTAL = "portal.pac.internal"
RUTA_SALUD  = "/salud.php"   # con salud.php desplegado, comprueba también MariaDB
# ═════════════════════════════════════════════════════════════════════════

BASE_DIR = os.path.dirname(sys.executable if getattr(sys, "frozen", False)
                           else os.path.abspath(__file__))
NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)

C = {
    "bg": "#1e1e2e", "panel": "#181825", "borde": "#313244", "texto": "#cdd6f4",
    "tenue": "#6c7086", "acento": "#89b4fa", "verde": "#a6e3a1", "verde_h": "#94d68f",
    "rojo": "#f38ba8", "rojo_h": "#e0778f", "rojo_osc": "#3b2030",
    "amarillo": "#f9e2af", "amarillo2": "#8a7d5c", "deshab": "#45475a",
    "oscuro": "#11111b",
}

ESTADO_UI = {
    "lista":       (C["verde"],    "Lista"),
    "arrancando":  (C["acento"],   "Iniciando servicios"),
    "degradada":   (C["rojo"],     "Degradada"),
    "transicion":  (C["acento"],   "En transición"),
    "pausada":     (C["amarillo"], "En pausa"),
    "guardada":    (C["amarillo"], "Estado guardado"),
    "apagada":     (C["tenue"],    "Apagada"),
    "desconocido": (C["rojo"],     "No encontrada"),
}

try:  # Nitidez en pantallas con escalado
    import ctypes
    ctypes.windll.shcore.SetProcessDpiAwareness(1)
except Exception:
    pass


def etiqueta(m, clave):
    nombre = m["puertos"][clave]
    return nombre if clave == PORTAL else f"{clave} ({nombre})"


def puerto_abierto(ip, puerto, timeout=TIMEOUT_PUERTO):
    try:
        with socket.create_connection((ip, puerto), timeout=timeout):
            return True
    except OSError:
        return False


def portal_responde(ip):
    """El portal contesta sin error 5xx. Sin salud.php, un 404 solo prueba que Apache vive."""
    # Sin verificar: la CA de FreeIPA no está en Windows y aquí no viajan credenciales
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    con = http.client.HTTPSConnection(ip, 443, timeout=2, context=ctx)
    try:
        con.request("GET", RUTA_SALUD, headers={"Host": HOST_PORTAL})
        return con.getresponse().status < 500
    except (OSError, http.client.HTTPException):
        return False
    finally:
        con.close()


def comprobar(ip, clave):
    return portal_responde(ip) if clave == PORTAL else puerto_abierto(ip, clave)


def estado_ui(raw, puertos, degradada=False):
    if raw is None:
        return "desconocido"
    if raw == "running":
        if puertos and all(puertos.values()):
            return "lista"
        return "degradada" if degradada else "arrancando"
    return {"paused": "pausada", "saved": "guardada", "aborted-saved": "guardada",
            "poweroff": "apagada", "aborted": "apagada"}.get(raw, "transicion")


# ═════════════════════════════ VIRTUALBOX ═════════════════════════════
class VBox:
    def __init__(self):
        self.cerrojo = threading.Lock()   # evita que VBoxManage coincida consigo mismo
        candidatos = [
            shutil.which("VBoxManage"),
            os.path.join(os.environ.get("VBOX_MSI_INSTALL_PATH", ""), "VBoxManage.exe"),
            r"C:\Program Files\Oracle\VirtualBox\VBoxManage.exe",
        ]
        self.exe = next((c for c in candidatos if c and os.path.isfile(c)), None)
        if not self.exe:
            raise RuntimeError("No se encuentra VBoxManage.exe. "
                               "Revisa la instalación de VirtualBox.")

    def _run(self, *args, timeout=60):
        try:
            with self.cerrojo:
                r = subprocess.run([self.exe, *args], capture_output=True, text=True,
                                   errors="replace", timeout=timeout, creationflags=NO_WINDOW)
        except subprocess.TimeoutExpired:
            return -1, f"error: VBoxManage no respondió en {timeout} s"
        return r.returncode, (r.stdout + r.stderr).strip()

    def _ok(self, *args, timeout=120):
        code, out = self._run(*args, timeout=timeout)
        if code != 0:
            errores = [re.sub(r"^VBoxManage(\.exe)?: error:\s*|^error:\s*", "", l).strip()
                       for l in out.splitlines() if "error:" in l]
            raise RuntimeError(errores[0] if errores else f"código {code}")

    @staticmethod
    def _nombres(texto):
        return re.findall(r'^"(.+)" \{', texto, re.M)

    def listar(self):
        _, out = self._run("list", "vms", timeout=30)
        return self._nombres(out)

    def en_ejecucion(self):
        """Incluye las pausadas."""
        code, out = self._run("list", "runningvms", timeout=30)
        if code != 0:
            raise RuntimeError("No se pudo obtener la lista de VMs en ejecución.")
        return set(self._nombres(out))

    def estado(self, vm):
        """Devuelve el VMState o None si no existe."""
        code, out = self._run("showvminfo", vm, "--machinereadable", timeout=30)
        if code != 0:
            return None
        m = re.search(r'^VMState="([\w-]+)"', out, re.M)
        return m.group(1) if m else None

    def arrancar(self, vm, modo):
        for intento in range(3):
            try:
                return self._ok("startvm", vm, "--type", modo)
            except RuntimeError as e:
                if "already locked" not in str(e) or intento == 2:
                    raise
                time.sleep(2)

    def control(self, vm, accion):
        self._ok("controlvm", vm, accion)

    def enter(self, vm):
        # shortcut: rodea el bloqueo del arranque sin corregirlo; quitar si se resuelve la causa
        self._ok("controlvm", vm, "keyboardputscancode", "1c", "9c")


class Cancelado(Exception):
    pass


# ═════════════════════════════ INTERFAZ ═════════════════════════════
class PanelPAC:
    def __init__(self, root):
        self.root = root
        self.cola = queue.Queue()
        self.cerrando = threading.Event()
        self.op_cancel = threading.Event()
        self.refrescar = threading.Event()
        self.ocupado = False
        self.inicio = None
        self.paso_texto, self.paso_inicio = "", None
        self._pulso = False
        self._anim_id = self._crono_id = None
        self.tarjetas = {}
        self.botones_accion = []
        self.checks = []
        self.ultimo = {}
        self.espera = {}             # VM en marcha sin estar lista -> desde cuándo
        self.fue_lista = set()
        self.vbox = None
        self.var_sin_cliente = tk.BooleanVar(value=False)
        self.var_forzar = tk.BooleanVar(value=False)

        # Factor de escala según los DPI de la pantalla (1.0 = 100 %)
        self.k = max(1.0, root.winfo_fpixels("1i") / 96)

        root.title("Panel de control - PAC")
        root.geometry(f"{self._px(920)}x{self._px(780)}")
        root.minsize(self._px(860), self._px(680))
        root.configure(bg=C["bg"])
        root.protocol("WM_DELETE_WINDOW", self._al_cerrar)

        self._estilos()
        self._construir_ui()

        try:
            self.vbox = VBox()
        except Exception as e:
            self.log(str(e), "error")
            self._set_estado("error")
            self._bloquear(True)
        else:
            self._set_estado("inactivo")
            threading.Thread(target=self._hilo_monitor, daemon=True).start()

        self._procesar_cola()

    def _px(self, n):
        return int(round(n * self.k))

    # ───────────── Construcción ─────────────
    def _estilos(self):
        s = ttk.Style(self.root)
        s.theme_use("clam")
        s.configure("PAC.Horizontal.TProgressbar", troughcolor=C["panel"],
                    background=C["acento"], bordercolor=C["panel"],
                    lightcolor=C["acento"], darkcolor=C["acento"],
                    thickness=self._px(6))

    def _led(self, padre, d, bg):
        cv = tk.Canvas(padre, width=self._px(d), height=self._px(d), bg=bg,
                       highlightthickness=0)
        m = self._px(1)
        led = cv.create_oval(m, m, self._px(d) - m, self._px(d) - m,
                             fill=C["tenue"], outline="")
        return cv, led

    def _construir_ui(self):
        # Cabecera
        cab = tk.Frame(self.root, bg=C["bg"])
        cab.pack(fill="x", padx=24, pady=(20, 10))
        izq = tk.Frame(cab, bg=C["bg"])
        izq.pack(side="left")
        tk.Label(izq, text="Laboratorio PAC", bg=C["bg"], fg=C["texto"],
                 font=("Segoe UI", 18, "bold")).pack(anchor="w")
        sub = "  →  ".join(f"{m['id']} {m['desc']}" for m in MAQUINAS)
        tk.Label(izq, text=f"VirtualBox  ·  {sub}", bg=C["bg"], fg=C["tenue"],
                 font=("Segoe UI", 9)).pack(anchor="w")

        pill = tk.Frame(cab, bg=C["panel"], padx=12, pady=6,
                        highlightbackground=C["borde"], highlightthickness=1)
        pill.pack(side="right")
        self.cv_led, self.led = self._led(pill, 14, C["panel"])
        self.cv_led.pack(side="left", padx=(0, 8))
        self.lbl_estado = tk.Label(pill, text="Inactivo", bg=C["panel"], fg=C["texto"],
                                   font=("Segoe UI", 10, "bold"))
        self.lbl_estado.pack(side="left")

        # Botones globales
        fr = tk.Frame(self.root, bg=C["bg"])
        fr.pack(fill="x", padx=24, pady=(6, 8))
        fr.columnconfigure((0, 1), weight=1, uniform="b")
        self._boton(fr, "▶   Arrancar laboratorio", C["verde"], C["verde_h"],
                    self.arrancar_todo).grid(row=0, column=0, sticky="ew", padx=(0, 8))
        self._boton(fr, "■   Detener laboratorio", C["rojo"], C["rojo_h"],
                    self.detener_todo).grid(row=0, column=1, sticky="ew", padx=(8, 0))

        # Opciones
        fo = tk.Frame(self.root, bg=C["bg"])
        fo.pack(fill="x", padx=24, pady=(0, 10))
        self._check(fo, f"Sin cliente (no arrancar {CLIENTE})",
                    self.var_sin_cliente).pack(side="left")
        self._check(fo, "Forzar apagado si una VM no responde",
                    self.var_forzar).pack(side="left", padx=(20, 0))
        self.lbl_resumen = tk.Label(fo, text="", bg=C["bg"], fg=C["tenue"],
                                    font=("Segoe UI", 9))
        self.lbl_resumen.pack(side="right")

        # Tarjetas de VMs
        fc = tk.Frame(self.root, bg=C["bg"])
        fc.pack(fill="x", padx=24, pady=(0, 12))
        ultimo = len(MAQUINAS) - 1
        for col, m in enumerate(MAQUINAS):
            fc.columnconfigure(col, weight=1, uniform="vm")
            self._tarjeta(fc, m).grid(row=0, column=col, sticky="nsew",
                                      padx=(0 if col == 0 else 6, 0 if col == ultimo else 6))

        # Progreso
        fp = tk.Frame(self.root, bg=C["bg"])
        fp.pack(fill="x", padx=24, pady=(0, 10))
        arriba = tk.Frame(fp, bg=C["bg"])
        arriba.pack(fill="x")
        self.lbl_paso = tk.Label(arriba, text="", bg=C["bg"], fg=C["tenue"],
                                 font=("Segoe UI", 9), anchor="w")
        self.lbl_paso.pack(side="left")
        self.lbl_tiempo = tk.Label(arriba, text="00:00", bg=C["bg"], fg=C["tenue"],
                                   font=("Consolas", 10))
        self.lbl_tiempo.pack(side="right")
        abajo = tk.Frame(fp, bg=C["bg"])
        abajo.pack(fill="x", pady=(4, 0))
        self.progreso = ttk.Progressbar(abajo, mode="determinate",
                                        style="PAC.Horizontal.TProgressbar")
        self.progreso.pack(side="left", fill="x", expand=True)
        self.btn_cancelar = self._boton_peq(abajo, "Cancelar", self.cancelar_op,
                                            accion=False)
        self.btn_cancelar.pack(side="right", padx=(10, 0))
        self.btn_cancelar.config(state="disabled")

        # Consola
        fl = tk.Frame(self.root, bg=C["borde"], padx=1, pady=1)
        fl.pack(fill="both", expand=True, padx=24)
        self.txt_log = scrolledtext.ScrolledText(
            fl, bg=C["panel"], fg=C["texto"], font=("Consolas", 10), relief="flat",
            bd=0, padx=10, pady=8, state=tk.DISABLED, wrap="word")
        self.txt_log.pack(fill="both", expand=True)
        for tag, color in (("hora", C["tenue"]), ("normal", C["texto"]),
                           ("info", C["acento"]), ("ok", C["verde"]),
                           ("warn", C["amarillo"]), ("error", C["rojo"])):
            self.txt_log.tag_config(tag, foreground=color)
        self.txt_log.tag_config("titulo", foreground=C["acento"],
                                font=("Consolas", 10, "bold"))

        # Barra inferior
        fi = tk.Frame(self.root, bg=C["bg"])
        fi.pack(fill="x", padx=24, pady=(8, 16))
        for texto, cmd in (("Limpiar", self._limpiar), ("Guardar log", self._guardar)):
            self._boton_peq(fi, texto, cmd, accion=False).pack(side="left", padx=(0, 6))
        self.lbl_ultimo = tk.Label(fi, text="", bg=C["bg"], fg=C["tenue"],
                                   font=("Segoe UI", 9))
        self.lbl_ultimo.pack(side="right")

    def _tarjeta(self, padre, m):
        marco = tk.Frame(padre, bg=C["borde"], padx=1, pady=1)
        t = tk.Frame(marco, bg=C["panel"], padx=12, pady=10)
        t.pack(fill="both", expand=True)

        cab = tk.Frame(t, bg=C["panel"])
        cab.pack(fill="x")
        cv, led = self._led(cab, 12, C["panel"])
        cv.pack(side="left", padx=(0, 8))
        tk.Label(cab, text=m["id"], bg=C["panel"], fg=C["texto"],
                 font=("Segoe UI", 12, "bold")).pack(side="left")
        tk.Label(cab, text=f"  {m['desc']}", bg=C["panel"], fg=C["tenue"],
                 font=("Segoe UI", 9)).pack(side="left")

        tk.Label(t, text=f"{m['ip']}  ·  {m['modo']}", bg=C["panel"], fg=C["acento"],
                 font=("Consolas", 9)).pack(anchor="w", pady=(6, 0))
        lbl_est = tk.Label(t, text="…", bg=C["panel"], fg=C["tenue"],
                           font=("Segoe UI", 10, "bold"))
        lbl_est.pack(anchor="w", pady=(2, 6))

        # Botones abajo (alineados entre tarjetas de distinta altura)
        fb = tk.Frame(t, bg=C["panel"])
        fb.pack(side="bottom", fill="x", pady=(10, 0))
        fb.columnconfigure((0, 1), weight=1, uniform="b")
        self._boton_peq(fb, "▶ Arrancar", lambda: self.arrancar_una(m)).grid(
            row=0, column=0, sticky="ew", padx=(0, 3))
        self._boton_peq(fb, "■ Detener", lambda: self.detener_una(m)).grid(
            row=0, column=1, sticky="ew", padx=(3, 0))

        # Indicadores de servicios
        fch = tk.Frame(t, bg=C["panel"])
        fch.pack(fill="x")
        chips = {}
        opcionales = m.get("opcionales", {})
        for i, (p, nombre) in enumerate({**m["puertos"], **opcionales}.items()):
            texto = nombre if p == PORTAL else f"{p} {nombre}"
            ch = tk.Label(fch, text=texto, bg=C["borde"], fg=C["tenue"],
                          font=("Segoe UI", 8), padx=6, pady=1)
            ch.grid(row=i // 3, column=i % 3, sticky="w", padx=(0, 4), pady=2)
            chips[p] = (ch, p in opcionales)

        self.tarjetas[m["id"]] = (cv, led, lbl_est, chips)
        return marco

    def _boton(self, padre, texto, color, hover, comando):
        b = tk.Button(padre, text=texto, command=comando, bg=color, fg=C["oscuro"],
                      activebackground=hover, activeforeground=C["oscuro"],
                      disabledforeground="#7f849c", font=("Segoe UI", 11, "bold"),
                      relief="flat", bd=0, cursor="hand2", pady=12)
        self._hover(b, color, hover)
        self.botones_accion.append(b)
        return b

    def _boton_peq(self, padre, texto, comando, accion=True):
        b = tk.Button(padre, text=texto, command=comando, bg=C["borde"], fg=C["texto"],
                      activebackground=C["deshab"], activeforeground=C["texto"],
                      disabledforeground=C["tenue"], font=("Segoe UI", 9),
                      relief="flat", bd=0, cursor="hand2", padx=10, pady=3)
        self._hover(b, C["borde"], C["deshab"])
        if accion:
            self.botones_accion.append(b)
        return b

    def _check(self, padre, texto, var):
        cb = tk.Checkbutton(padre, text=texto, variable=var, bg=C["bg"], fg=C["texto"],
                            activebackground=C["bg"], activeforeground=C["texto"],
                            selectcolor=C["panel"], font=("Segoe UI", 9), bd=0,
                            highlightthickness=0, cursor="hand2")
        self.checks.append(cb)
        return cb

    @staticmethod
    def _hover(b, color, hover):
        b.color, b.hover = color, hover
        b.bind("<Enter>", lambda e: b["state"] == "normal" and b.config(bg=b.hover))
        b.bind("<Leave>", lambda e: b["state"] == "normal" and b.config(bg=b.color))

    def _bloquear(self, bloquear):
        for b in self.botones_accion:
            b.config(state="disabled" if bloquear else "normal",
                     bg=C["deshab"] if bloquear else b.color,
                     cursor="arrow" if bloquear else "hand2")
        for cb in self.checks:
            cb.config(state="disabled" if bloquear else "normal")

    # ───────────── Estado visual ─────────────
    def _set_estado(self, estado):
        color, texto = {"inactivo": (C["tenue"], "Inactivo"),
                        "trabajando": (C["amarillo"], "Ejecutando…"),
                        "ok": (C["verde"], "Completado"),
                        "cancelado": (C["amarillo"], "Cancelado"),
                        "error": (C["rojo"], "Error")}[estado]
        self.cv_led.itemconfig(self.led, fill=color)
        self.lbl_estado.config(text=texto)
        if estado == "trabajando":
            self._animar_led()

    def _animar_led(self):
        if not self.ocupado:
            return
        self._pulso = not self._pulso
        self.cv_led.itemconfig(self.led, fill=C["amarillo"] if self._pulso
                               else C["amarillo2"])
        self._anim_id = self.root.after(500, self._animar_led)

    def _actualizar_cronometro(self):
        if not self.ocupado:
            return
        ahora = time.time()
        self.lbl_tiempo.config(text=self._fmt(ahora - self.inicio))
        if self.paso_texto:
            self.lbl_paso.config(
                text=f"{self.paso_texto}  ·  {self._fmt(ahora - self.paso_inicio)}")
        self._crono_id = self.root.after(500, self._actualizar_cronometro)

    def _parar_animaciones(self):
        for aid in (self._anim_id, self._crono_id):
            if aid:
                try:
                    self.root.after_cancel(aid)
                except Exception:
                    pass
        self._anim_id = self._crono_id = None

    @staticmethod
    def _fmt(seg):
        m, s = divmod(int(seg), 60)
        return f"{m:02d}:{s:02d}"

    def _pintar_estados(self, datos):
        listas = 0
        for vm_id, (est, puertos) in datos.items():
            cv, led, lbl, chips = self.tarjetas[vm_id]
            color, texto = ESTADO_UI[est]
            cv.itemconfig(led, fill=color)
            lbl.config(text=texto, fg=color)
            for p, (ch, opcional) in chips.items():
                abierto = puertos.get(p)
                if abierto is None:
                    ch.config(bg=C["borde"], fg=C["tenue"])
                elif abierto:
                    ch.config(bg=C["verde"], fg=C["oscuro"])
                elif opcional:
                    ch.config(bg=C["borde"], fg=C["amarillo"])
                else:
                    ch.config(bg=C["rojo_osc"], fg=C["rojo"])
            listas += est == "lista"
        self.ultimo = {k: v[0] for k, v in datos.items()}
        self.lbl_resumen.config(text=f"{listas}/{len(MAQUINAS)} VMs listas")

    # ───────────── Log ─────────────
    def log(self, mensaje, tipo="normal"):
        self.txt_log.config(state=tk.NORMAL)
        self.txt_log.insert(tk.END, f"[{datetime.now():%H:%M:%S}] ", "hora")
        self.txt_log.insert(tk.END, mensaje + "\n", tipo)
        self.txt_log.see(tk.END)
        self.txt_log.config(state=tk.DISABLED)

    def _limpiar(self):
        self.txt_log.config(state=tk.NORMAL)
        self.txt_log.delete("1.0", tk.END)
        self.txt_log.config(state=tk.DISABLED)

    def _guardar(self):
        ruta = filedialog.asksaveasfilename(
            initialdir=BASE_DIR, initialfile=f"log_PAC_{datetime.now():%Y%m%d_%H%M%S}.txt",
            defaultextension=".txt", filetypes=[("Texto", "*.txt")])
        if ruta:
            try:
                with open(ruta, "w", encoding="utf-8") as f:
                    f.write(self.txt_log.get("1.0", tk.END))
            except OSError as e:
                messagebox.showerror("Guardar log", f"No se pudo guardar el log:\n{e}")
                return
            self.log(f"Log guardado en {ruta}", "info")

    # ───────────── Acciones (botones) ─────────────
    def arrancar_todo(self):
        sin_cliente = self.var_sin_cliente.get()
        maquinas = [m for m in MAQUINAS if not (sin_cliente and m["id"] == CLIENTE)]

        def tarea():
            if sin_cliente:
                self._log_hilo(f"[{CLIENTE}] Omitida (sin cliente)", "warn")
            self._arrancar(maquinas)

        total = sum(1 + len(m["puertos"]) for m in maquinas)
        self._lanzar("Arrancando laboratorio", tarea, total)

    def detener_todo(self):
        if not messagebox.askyesno(
                "Detener laboratorio",
                "Se enviará el apagado ordenado a VM3, VM2 y VM1.\n\n¿Continuar?"):
            return
        ids = [m["id"] for m in reversed(MAQUINAS)]
        forzar = self.var_forzar.get()
        self._lanzar("Deteniendo laboratorio",
                     lambda: self._detener(ids, forzar, "Laboratorio detenido"), len(ids))

    def arrancar_una(self, m):
        idx = MAQUINAS.index(m)
        previas = [p["id"] for p in MAQUINAS[:idx] if self.ultimo.get(p["id"]) != "lista"]
        if previas and not messagebox.askyesno(
                "Dependencias no disponibles",
                f"{m['id']} depende de {', '.join(previas)}, que todavía no "
                f"{'está lista' if len(previas) == 1 else 'están listas'}.\n\n"
                "¿Arrancarla igualmente?"):
            return
        self._lanzar(f"Arrancando {m['id']}", lambda: self._arrancar([m], resumen=False),
                     1 + len(m["puertos"]))

    def detener_una(self, m):
        idx = MAQUINAS.index(m)
        dependientes = [d["id"] for d in MAQUINAS[idx + 1:]
                        if self.ultimo.get(d["id"]) in ("lista", "arrancando", "degradada",
                                                        "transicion", "pausada")]
        if dependientes and not messagebox.askyesno(
                "Hay VMs que dependen de esta",
                f"{', '.join(dependientes)} "
                f"{'sigue en marcha y depende' if len(dependientes) == 1 else 'siguen en marcha y dependen'} "
                f"de {m['id']}.\n\n"
                f"¿Apagar {m['id']} igualmente?"):
            return
        forzar = self.var_forzar.get()
        self._lanzar(f"Deteniendo {m['id']}",
                     lambda: self._detener([m["id"]], forzar, None), 1)

    def cancelar_op(self):
        if self.ocupado and not self.op_cancel.is_set():
            self.op_cancel.set()
            self.btn_cancelar.config(state="disabled")
            self.log("Cancelando… (se detendrá tras la comprobación en curso)", "warn")

    # ───────────── Motor de ejecución ─────────────
    def _lanzar(self, titulo, tarea, total):
        if self.ocupado or not self.vbox:
            return
        self.ocupado = True
        self.op_cancel.clear()
        self.inicio = time.time()
        self.progreso.config(maximum=max(total, 1), value=0)
        self._bloquear(True)
        self.btn_cancelar.config(state="normal")
        self.log(f"──── {titulo} ────", "titulo")
        self._set_estado("trabajando")
        self._actualizar_cronometro()

        def trabajo():
            resultado = "error"
            try:
                tarea()
                resultado = "ok"
            except Cancelado:
                resultado = "cancelado"
            except Exception as e:
                self._log_hilo(f"✖ {e}", "error")
            finally:
                self.cola.put(("fin", resultado))

        threading.Thread(target=trabajo, daemon=True).start()

    # Utilidades del hilo de trabajo (no tocan la interfaz, solo la cola)
    def _log_hilo(self, mensaje, tipo="normal"):
        self.cola.put(("log", (mensaje, tipo)))

    def _paso(self, texto):
        self.cola.put(("paso", texto))

    def _avance(self):
        self.cola.put(("avance", 1))

    def _dormir(self, seg):
        if self.op_cancel.wait(seg):
            raise Cancelado()

    def _comprobar_cancelacion(self):
        if self.op_cancel.is_set():
            raise Cancelado()

    def _control(self, n, accion):
        try:
            self.vbox.control(n, accion)
        except RuntimeError as e:
            raise RuntimeError(f"[{n}] Falló 'controlvm {accion}': {e}")

    # ── Arranque ──
    def _arrancar(self, maquinas, resumen=True):
        inicio_total = time.time()
        for idx, m in enumerate(maquinas):
            self._comprobar_cancelacion()
            n = m["id"]
            siguientes = " No se arrancan las siguientes." if idx < len(maquinas) - 1 else ""

            est = self.vbox.estado(n)
            if est is None:
                raise RuntimeError(f"[{n}] No se puede leer el estado de la VM. "
                                   f"Comprueba que existe en VirtualBox.{siguientes}")
            if est == "paused":
                self._log_hilo(f"[{n}] Estaba en pausa. Reanudando…", "warn")
                self._control(n, "resume")
            elif est == "running":
                self._log_hilo(f"[{n}] Ya estaba en ejecución. Comprobando servicios…",
                               "info")
            else:
                if est in ("saved", "aborted-saved"):
                    self._log_hilo(f"[{n}] Restaurando estado guardado "
                                   f"({m['desc']}, modo {m['modo']})…")
                    self._log_hilo(f"[{n}] Comprueba la hora al terminar: Kerberos "
                                   "tolera 5 minutos de desfase.", "warn")
                else:
                    self._log_hilo(f"[{n}] Arrancando ({m['desc']}, modo {m['modo']})…")
                try:
                    self.vbox.arrancar(n, m["modo"])
                except RuntimeError as e:
                    raise RuntimeError(f"[{n}] VBoxManage no pudo arrancar la VM: {e}")
            self.refrescar.set()
            self._avance()

            inicio = time.time()
            # VM ya en marcha: no se envía Enter a VM3 (gui), podría escribir en una ventana abierta
            proximo_enter = (float("inf") if est in ("running", "paused") and m["modo"] == "gui"
                             else inicio + ESPERA_ENTER)
            for p in m["puertos"]:
                self._paso(f"{n} · esperando {etiqueta(m, p)}")
                while not comprobar(m["ip"], p):
                    if time.time() - inicio > TIMEOUT_ARRANQUE:
                        raise RuntimeError(
                            f"[{n}] {etiqueta(m, p)} no responde tras "
                            f"{TIMEOUT_ARRANQUE} s. Revisa la VM antes de continuar."
                            f"{siguientes}")
                    if self.vbox.estado(n) in ("poweroff", "aborted"):
                        raise RuntimeError(f"[{n}] La VM se ha apagado mientras se "
                                           f"esperaban sus servicios.{siguientes}")
                    if p == 22 and time.time() >= proximo_enter:
                        self._enviar_enter(n, time.time() - inicio)
                        proximo_enter = time.time() + REINTENTO_ENTER
                    self._dormir(SONDEO)
                self._log_hilo(f"    {etiqueta(m, p)}: OK", "ok")
                self._avance()
                self.refrescar.set()

            self._log_hilo(f"[{n}] Lista en {time.time() - inicio:.0f} s", "ok")

        if resumen:
            self._log_hilo(f"Laboratorio listo en {time.time() - inicio_total:.0f} s", "ok")

    def _enviar_enter(self, n, espera):
        self._log_hilo(f"[{n}] Sin SSH tras {espera:.0f} s: enviando Enter", "warn")
        try:
            self.vbox.enter(n)
        except RuntimeError as e:
            self._log_hilo(f"[{n}] No se pudo enviar Enter: {e}", "warn")

    # ── Apagado ──
    def _detener(self, ids, forzar, mensaje_final):
        for idx, n in enumerate(ids):
            self._comprobar_cancelacion()
            siguientes = " No se apagan las siguientes." if idx < len(ids) - 1 else ""

            if n not in self.vbox.en_ejecucion():
                self._log_hilo(f"[{n}] No está en ejecución.", "info")
                self._avance()
                continue

            # En pausa, el sistema invitado no atiende el botón de encendido
            if self.vbox.estado(n) == "paused":
                self._log_hilo(f"[{n}] Estaba en pausa. Reanudando…", "warn")
                self._control(n, "resume")

            self._log_hilo(f"[{n}] Apagado ordenado (ACPI)…")
            self._control(n, "acpipowerbutton")
            self.refrescar.set()
            self._paso(f"{n} · esperando a que se apague")

            inicio, forzada = time.time(), False
            while n in self.vbox.en_ejecucion():
                if time.time() - inicio > TIMEOUT_APAGADO:
                    if forzar:
                        self._log_hilo(f"[{n}] No responde: apagado forzado", "warn")
                        self._control(n, "poweroff")
                        forzada = True
                        break
                    if n == CLIENTE:
                        self._log_hilo(
                            f"[{n}] Si tiene una sesión GNOME abierta, pon en "
                            "Configuración › Energía › Botón de encendido: «Apagar», "
                            "o cierra la sesión gráfica.", "warn")
                    raise RuntimeError(
                        f"[{n}] No se ha apagado tras {TIMEOUT_APAGADO} s. Revísala o "
                        f"marca «Forzar apagado».{siguientes}")
                self._dormir(SONDEO)

            texto = "Apagada (forzado)" if forzada else "Apagada"
            self._log_hilo(f"[{n}] {texto} en {time.time() - inicio:.0f} s",
                           "warn" if forzada else "ok")
            self._avance()
            self.refrescar.set()

        if mensaje_final:
            self._log_hilo(mensaje_final, "ok")

    # ───────────── Monitor de estado ─────────────
    def _validar_config(self):
        existentes = self.vbox.listar()
        faltan = [m["id"] for m in MAQUINAS if m["id"] not in existentes]
        if not faltan:
            self._log_hilo(f"Conectado a VirtualBox. {len(MAQUINAS)} VMs encontradas.",
                           "info")
            return
        for f in faltan:
            self._log_hilo(f"La VM '{f}' no existe en VirtualBox.", "error")
        if existentes:
            self._log_hilo("VMs disponibles: " + ", ".join(existentes), "warn")

    def _degradada(self, vm_id, raw, lista):
        """Servicio caído tras haber estado lista, o sin completarse en TIMEOUT_ARRANQUE."""
        if raw != "running":
            self.espera.pop(vm_id, None)
            self.fue_lista.discard(vm_id)
            return False
        if lista:
            self.espera.pop(vm_id, None)
            self.fue_lista.add(vm_id)
            return False
        inicio = self.espera.setdefault(vm_id, time.monotonic())
        return vm_id in self.fue_lista or time.monotonic() - inicio > TIMEOUT_ARRANQUE

    def _hilo_monitor(self):
        try:
            self._validar_config()
        except Exception as e:
            self._log_hilo(f"No se pudo consultar VirtualBox: {e}", "error")

        with ThreadPoolExecutor(max_workers=8) as pool:
            while not self.cerrando.is_set():
                datos = {}
                for m in MAQUINAS:
                    try:
                        raw = self.vbox.estado(m["id"])
                    except Exception:
                        raw = None
                    puertos = {}
                    if raw == "running":
                        claves = [*m["puertos"], *m.get("opcionales", {})]
                        resultados = pool.map(lambda c, ip=m["ip"]: comprobar(ip, c), claves)
                        puertos = dict(zip(claves, resultados))
                    obligatorios = {c: puertos.get(c) for c in m["puertos"]}
                    lista = bool(puertos) and all(obligatorios.values())
                    degradada = self._degradada(m["id"], raw, lista)
                    datos[m["id"]] = (estado_ui(raw, puertos and obligatorios, degradada),
                                      puertos)
                self.cola.put(("estados", datos))
                self.refrescar.wait(INTERVALO_MONITOR)
                self.refrescar.clear()

    # ───────────── Comunicación hilos → interfaz ─────────────
    def _procesar_cola(self):
        try:
            while True:
                tipo, dato = self.cola.get_nowait()
                if tipo == "log":
                    self.log(*dato)
                elif tipo == "estados":
                    self._pintar_estados(dato)
                elif tipo == "paso":
                    self.paso_texto, self.paso_inicio = dato, time.time()
                elif tipo == "avance":
                    self.progreso["value"] = min(self.progreso["value"] + dato,
                                                 self.progreso["maximum"])
                elif tipo == "fin":
                    self._finalizar(dato)
        except queue.Empty:
            pass
        self.root.after(100, self._procesar_cola)

    def _finalizar(self, resultado):
        duracion = self._fmt(time.time() - self.inicio)
        self.ocupado = False
        self._parar_animaciones()
        self.paso_texto = ""
        self.lbl_paso.config(text="")
        self.lbl_tiempo.config(text=duracion)
        self.btn_cancelar.config(state="disabled")

        if resultado == "ok":
            self.progreso["value"] = self.progreso["maximum"]
            self.log(f"✔ Completado en {duracion}", "ok")
            self._set_estado("ok")
        elif resultado == "cancelado":
            self.log(f"Operación cancelada por el usuario ({duracion})", "warn")
            self._set_estado("cancelado")
        else:
            self.log(f"✖ Operación interrumpida por un error ({duracion})", "error")
            self._set_estado("error")

        self.lbl_ultimo.config(text=f"Última ejecución: {datetime.now():%H:%M:%S}")
        self._bloquear(False)
        self.refrescar.set()

    def _al_cerrar(self):
        if self.ocupado and not messagebox.askyesno(
                "Operación en curso",
                "Hay una operación en marcha y se interrumpirá.\n"
                "Las VMs ya procesadas se quedarán como están; la que esté "
                "arrancando o apagándose terminará por su cuenta.\n\n"
                "¿Cerrar de todos modos?"):
            return
        self.cerrando.set()
        self.op_cancel.set()
        self.refrescar.set()
        self.root.destroy()


if __name__ == "__main__":
    root = tk.Tk()
    PanelPAC(root)
    root.mainloop()