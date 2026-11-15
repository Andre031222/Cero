import socket
import subprocess
import sys
import time

puerto, binario, cuantas, forma = int(sys.argv[1]), sys.argv[2], int(sys.argv[3]), sys.argv[4]
cabecera = b"Content-Length: 10485760\r\n\r\nx" if forma == "longitud" else b"Transfer-Encoding: chunked\r\n\r\na00000\r\nx"
servidor = subprocess.Popen([binario, str(puerto)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(0.5)


def memoria():
    rss, vsz = subprocess.check_output(["ps", "-o", "rss=,vsz=", "-p", str(servidor.pid)]).split()
    return f"RSS {int(rss) // 1024} MB, virtual {int(vsz) // 1024} MB"


antes = memoria()
conexiones = []
for _ in range(cuantas):
    cliente = socket.create_connection(("127.0.0.1", puerto))
    cliente.sendall(b"POST /eco HTTP/1.1\r\nHost: x\r\n" + cabecera)
    conexiones.append(cliente)
time.sleep(2)
print(f"{cuantas} conexiones que anuncian 10 MiB ({forma}) y mandan 1 octeto  antes {antes}  después {memoria()}")
servidor.kill()
