import socket
import struct
import subprocess
import sys
import threading
import time

puerto, binario, cuantos = int(sys.argv[1]), sys.argv[2], int(sys.argv[3])


def entero(valor, prefijo):
    tope = (1 << prefijo) - 1
    if valor < tope:
        return bytes([valor])
    octetos = [tope]
    valor -= tope
    while valor >= 128:
        octetos.append(valor % 128 | 0x80)
        valor //= 128
    octetos.append(valor)
    return bytes(octetos)


def literal(nombre, valor):
    return b"\x00" + entero(len(nombre), 7) + nombre + entero(len(valor), 7) + valor


def trama(tipo, banderas, flujo, carga=b""):
    return struct.pack(">I", len(carga))[1:] + bytes([tipo, banderas]) + struct.pack(">I", flujo) + carga


def rss(pid):
    return int(subprocess.check_output(["ps", "-o", "rss=", "-p", str(pid)]).strip())


servidor = subprocess.Popen([binario, str(puerto)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(0.5)
cliente = socket.create_connection(("127.0.0.1", puerto))
pong = threading.Event()


def leer():
    pendiente = b""
    while True:
        try:
            llegado = cliente.recv(65536)
        except OSError:
            return
        if not llegado:
            return
        pendiente += llegado
        while len(pendiente) >= 9:
            largo = int.from_bytes(pendiente[:3], "big")
            if len(pendiente) < 9 + largo:
                break
            if pendiente[3] == 6 and pendiente[4] & 1:
                pong.set()
            pendiente = pendiente[9 + largo:]


threading.Thread(target=leer, daemon=True).start()
cliente.sendall(b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + trama(4, 0, 0))
time.sleep(0.2)
antes = rss(servidor.pid)
bloque = b"\x82\x86\x84" + b"\x0f\x0d\x011" + literal(b"x-relleno", b"r" * 4000)
for i in range(cuantos):
    flujo = 2 * i + 1
    cliente.sendall(trama(1, 4, flujo, bloque) + trama(0, 0, flujo, b"xx"))
cliente.sendall(trama(6, 0, 0, b"\0" * 8))
pong.wait(60)
time.sleep(0.5)
print(f"{cuantos} flujos cortados  RSS antes {antes} KB  después {rss(servidor.pid)} KB  responde al PING: {pong.is_set()}")
servidor.kill()
