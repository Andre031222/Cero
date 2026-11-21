import base64, json, os, socket, subprocess, sys, time

PUERTO = int(sys.argv[1])
MODO = sys.argv[2]


def estado():
    s = socket.create_connection(('127.0.0.1', PUERTO))
    s.sendall(b'GET /estado HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n')
    datos = b''
    while True:
        d = s.recv(65536)
        if not d:
            break
        datos += d
    s.close()
    cuantos, uso, pid, vuelo = json.loads(datos.split(b'\r\n\r\n', 1)[1])
    rss = int(subprocess.check_output(['ps', '-o', 'rss=', '-p', str(pid)]).strip()) * 1024
    return {'abiertos': cuantos, 'php_MiB': round(uso / 2**20, 2), 'rss_MiB': round(rss / 2**20, 2), 'enVuelo': vuelo}


def conectar(camino, recepcion=None):
    s = socket.socket()
    if recepcion:
        s.setsockopt(socket.SOL_SOCKET, socket.SO_RCVBUF, recepcion)
    s.connect(('127.0.0.1', PUERTO))
    clave = base64.b64encode(os.urandom(16)).decode()
    s.sendall(f'GET {camino} HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {clave}\r\nSec-WebSocket-Version: 13\r\n\r\n'.encode())
    cabeza = b''
    while b'\r\n\r\n' not in cabeza:
        cabeza += s.recv(1)
    assert cabeza.split(b' ')[1] in (b'101', b'200'), cabeza
    return s


if MODO == 'ociosas':
    cuantas = int(sys.argv[3])
    camino = sys.argv[4] if len(sys.argv) > 4 else '/ws'
    print('antes  ', estado())
    todas = [conectar(camino) for _ in range(cuantas)]
    time.sleep(0.5)
    print(f'con {cuantas}', estado())
    for s in todas:
        s.close()
    time.sleep(0.5)
    print('después', estado())

if MODO == 'lento':
    camino = sys.argv[3] if len(sys.argv) > 3 else '/ws'
    lento = conectar(camino, recepcion=4096)
    rapido = conectar(camino)
    rapido.settimeout(0.05)
    inicio = time.time()
    leidos = 0
    while time.time() - inicio < 5:
        hasta = time.time() + 0.5
        while time.time() < hasta:
            try:
                leidos += len(rapido.recv(1 << 20))
            except socket.timeout:
                pass
        e = estado()
        e['s'] = round(time.time() - inicio, 1)
        e['rapido_MiB'] = round(leidos / 2**20, 1)
        print(e)
