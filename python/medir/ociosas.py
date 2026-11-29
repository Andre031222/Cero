import socket
import subprocess
import sys
import time

PUERTO = int(sys.argv[1])
N = int(sys.argv[2])
PREAMBULO = b"PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" + b"\x00\x00\x00\x04\x00\x00\x00\x00\x00"
GET = b"GET / HTTP/1.1\r\nHost: x\r\n\r\n"


def rss(pid):
    return int(subprocess.run(["ps", "-o", "rss=", "-p", str(pid)], capture_output=True, text=True).stdout) * 1024


def medir(primero):
    servidor = subprocess.Popen([sys.executable, "-B", "-m", "cero.conforme", str(PUERTO)],
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(1.5)
    con = socket.create_connection(("127.0.0.1", PUERTO))
    con.sendall(primero)
    con.recv(65536)
    con.close()
    time.sleep(0.5)
    base = rss(servidor.pid)
    abiertas = []
    for _ in range(N):
        s = socket.create_connection(("127.0.0.1", PUERTO))
        s.sendall(primero)
        s.recv(65536)
        abiertas.append(s)
    time.sleep(1.5)
    lleno = rss(servidor.pid)
    for s in abiertas:
        s.close()
    servidor.kill()
    servidor.wait()
    return base, lleno


for nombre, primero in (("http/1.1", GET), ("h2", PREAMBULO)):
    base, lleno = medir(primero)
    print(f"{nombre}: base {base / 2**20:.1f} MiB, con {N} ociosas {lleno / 2**20:.1f} MiB, "
          f"{(lleno - base) / N / 1024:.0f} KiB por conexión")
