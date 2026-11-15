import socket
import subprocess
import sys
import time

puerto, binario, cuantas = int(sys.argv[1]), sys.argv[2], int(sys.argv[3])
servidor = subprocess.Popen([binario, str(puerto)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(0.5)
cliente = socket.create_connection(("127.0.0.1", puerto))
empezo = time.time()
try:
    cliente.sendall(b"GET / HTTP/1.1\r\nHost: x\r\n" + (b"X-Repe: " + b"a" * 100 + b"\r\n") * cuantas + b"\r\n")
except OSError:
    pass
estado = cliente.recv(200).split(b"\r\n")[0].decode()
segundos = time.time() - empezo
rss = int(subprocess.check_output(["ps", "-o", "rss=", "-p", str(servidor.pid)]).strip())
print(f"{cuantas} líneas repetidas  {estado}  {segundos:.2f} s  RSS {rss} KB")
servidor.kill()
