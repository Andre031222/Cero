import socket
import subprocess
import sys
import threading
import time

if len(sys.argv) < 5 or sys.argv[1] not in ("trozos", "lentos"):
    print("uso: memoria-abuso.py (trozos | lentos) <conexiones> <puerto> <orden del servidor de conformidad>")
    raise SystemExit(2)
caso, conexiones, puerto, orden = sys.argv[1], int(sys.argv[2]), int(sys.argv[3]), sys.argv[4:]
servidor = subprocess.Popen(orden + [str(puerto)], stderr=subprocess.DEVNULL)
time.sleep(1)


def rss():
    return int(subprocess.check_output(["ps", "-o", "rss=", "-p", str(servidor.pid)]))


inicial = rss()
pico = inicial
terminado = threading.Event()


def vigilar():
    global pico
    while not terminado.is_set():
        pico = max(pico, rss())
        time.sleep(0.05)


def trozos():
    with socket.create_connection(("127.0.0.1", puerto)) as s:
        s.sendall(b"POST /eco HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n")
        try:
            for _ in range(100):
                s.sendall(b"1\r\na\r\n" * 100_000)
            s.sendall(b"0\r\n\r\n")
            print(s.recv(40).split(b"\r\n")[0].decode())
        except OSError as fallo:
            print("cortada:", fallo.__class__.__name__)


def lentos():
    with socket.create_connection(("127.0.0.1", puerto)) as s:
        s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, 4096)
        s.sendall(b"GET /descarga HTTP/1.1\r\nHost: x\r\n\r\n")
        time.sleep(4)


threading.Thread(target=vigilar, daemon=True).start()
hilos = [threading.Thread(target=trozos if caso == "trozos" else lentos) for _ in range(conexiones)]
for hilo in hilos:
    hilo.start()
for hilo in hilos:
    hilo.join()
terminado.set()
servidor.kill()
print(f"{caso} × {conexiones}: {inicial} KB al arrancar, pico {pico} KB")
