import os, socket, struct, sys, time, base64

HOST, PORT = '127.0.0.1', int(sys.argv[1])


def xor(carga, m):
    if not carga:
        return carga
    rep = (m * (len(carga) // 4 + 1))[:len(carga)]
    return (int.from_bytes(carga, 'big') ^ int.from_bytes(rep, 'big')).to_bytes(len(carga), 'big')


class Cliente:
    def __init__(self):
        self.s = socket.create_connection((HOST, PORT), timeout=10)
        clave = base64.b64encode(os.urandom(16)).decode()
        self.s.sendall(f"GET / HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {clave}\r\nSec-WebSocket-Version: 13\r\n\r\n".encode())
        self.buf = b''
        while b'\r\n\r\n' not in self.buf:
            self.buf += self.s.recv(4096)
        cabeza, self.buf = self.buf.split(b'\r\n\r\n', 1)
        assert cabeza.startswith(b'HTTP/1.1 101'), cabeza

    def marco(self, op, carga=b'', fin=True, rsv=0, mascara=True, partir=None):
        n = len(carga)
        b0 = (0x80 if fin else 0) | (rsv << 4) | op
        bm = 0x80 if mascara else 0
        if n < 126:
            cab = bytes([b0, bm | n])
        elif n < 65536:
            cab = bytes([b0, bm | 126]) + struct.pack('!H', n)
        else:
            cab = bytes([b0, bm | 127]) + struct.pack('!Q', n)
        if mascara:
            m = os.urandom(4)
            carga = xor(carga, m)
            cab += m
        datos = cab + carga
        try:
            if partir:
                for i in range(0, len(datos), partir):
                    self.s.sendall(datos[i:i + partir])
                    time.sleep(0.0005)
            else:
                self.s.sendall(datos)
        except (BrokenPipeError, ConnectionResetError):
            pass

    def leer(self, espera=2.0):
        self.s.settimeout(espera)
        while True:
            if len(self.buf) >= 2:
                n = self.buf[1] & 0x7f
                d = 2
                listo = True
                if n == 126:
                    listo = len(self.buf) >= 4
                    if listo:
                        n = struct.unpack('!H', self.buf[2:4])[0]; d = 4
                elif n == 127:
                    listo = len(self.buf) >= 10
                    if listo:
                        n = struct.unpack('!Q', self.buf[2:10])[0]; d = 10
                if listo and len(self.buf) >= d + n:
                    op, fin = self.buf[0] & 0x0f, bool(self.buf[0] & 0x80)
                    carga = self.buf[d:d + n]
                    self.buf = self.buf[d + n:]
                    return (op, fin, carga)
            try:
                datos = self.s.recv(1 << 20)
            except socket.timeout:
                return None
            except ConnectionResetError:
                return 'reset'
            if not datos:
                return 'eof'
            self.buf += datos

    def cierre(self):
        while True:
            m = self.leer()
            if m is None or isinstance(m, str):
                return m
            if m[0] == 8:
                codigo = struct.unpack('!H', m[2][:2])[0] if len(m[2]) >= 2 else 1005
                return (codigo, self.leer())


casos = []


def caso(nombre):
    def deco(f):
        casos.append((nombre, f))
        return f
    return deco


def eco(op, carga, **kw):
    c = Cliente()
    c.marco(op, carga, **kw)
    m = c.leer(10)
    assert m and not isinstance(m, str) and m[0] == op and m[2] == carga, (m if isinstance(m, str) or m is None else (m[0], len(m[2])))
    c.marco(8, struct.pack('!H', 1000))
    r = c.cierre()
    assert r[0] == 1000 and r[1] == 'eof', r


def protocolo(envio, esperado=(1002,), antes=None):
    c = Cliente()
    envio(c)
    for a in antes or []:
        m = c.leer()
        assert m and not isinstance(m, str) and m[0] == a[0] and m[2] == a[1], m
    r = c.cierre()
    assert r is not None and not isinstance(r, str) and r[0] in esperado and r[1] in ('eof', 'reset'), r


for i, n in enumerate([0, 125, 126, 127, 128, 65535, 65536]):
    caso(f'1.1.{i+1} texto de {n}')(lambda n=n: eco(1, b'*' * n))
    caso(f'1.2.{i+1} binario de {n}')(lambda n=n: eco(2, b'\xfe' * n))
caso('1.1.8 texto de 65536 en trozos de 997')(lambda: eco(1, b'*' * 65536, partir=997))
caso('1.2.8 binario de 65536 en trozos de 997')(lambda: eco(2, b'\xfe' * 65536, partir=997))


def pingpong(carga, partir=None):
    c = Cliente()
    c.marco(9, carga, partir=partir)
    m = c.leer()
    assert m and m[0] == 10 and m[2] == carga, m


caso('2.1 ping vacío')(lambda: pingpong(b''))
caso('2.2 ping con texto')(lambda: pingpong(b'Hello, world!'))
caso('2.3 ping binario')(lambda: pingpong(b'\x00\xff\xfe\xfd\xfc\xfb\x00\xff'))
caso('2.4 ping de 125')(lambda: pingpong(b'\xfe' * 125))
caso('2.5 ping de 126')(lambda: protocolo(lambda c: c.marco(9, b'\xfe' * 126)))
caso('2.6 ping de 125 de a un octeto')(lambda: pingpong(b'\xfe' * 125, partir=1))


def pong_suelto():
    c = Cliente()
    c.marco(10, b'sin pedir')
    c.marco(1, b'despues')
    m = c.leer()
    assert m[0] == 1 and m[2] == b'despues', m


caso('2.7/2.8 pong sin ping')(pong_suelto)


def diez(partir=None):
    c = Cliente()
    for i in range(10):
        c.marco(9, b'payload-%d' % i, partir=partir)
    for i in range(10):
        m = c.leer()
        assert m[0] == 10 and m[2] == b'payload-%d' % i, m


caso('2.10 diez pings')(diez)
caso('2.11 diez pings partidos')(lambda: diez(1))

caso('3.1 RSV=1 en texto')(lambda: protocolo(lambda c: c.marco(1, b'Hello', rsv=1)))
caso('3.2 eco y luego RSV=2')(lambda: protocolo(lambda c: (c.marco(1, b'Hello'), c.marco(1, b'Hello', rsv=2)), antes=[(1, b'Hello')]))
caso('3.3 eco, RSV=3 y ping')(lambda: protocolo(lambda c: (c.marco(1, b'Hello'), c.marco(1, b'Hello', rsv=3), c.marco(9)), antes=[(1, b'Hello')]))
caso('3.4 RSV=4 partido')(lambda: protocolo(lambda c: c.marco(1, b'Hello', rsv=4, partir=1)))
caso('3.5 RSV=5 en binario')(lambda: protocolo(lambda c: c.marco(2, b'\xff' * 8, rsv=5)))
caso('3.6 RSV=6 en ping')(lambda: protocolo(lambda c: c.marco(9, b'Hello', rsv=6)))
caso('3.7 RSV=7 en cierre')(lambda: protocolo(lambda c: c.marco(8, struct.pack('!H', 1000), rsv=7)))
for op in [3, 4, 5, 6, 7, 11, 12, 13, 14, 15]:
    caso(f'4.x código {op}')(lambda op=op: protocolo(lambda c: c.marco(op, b'x')))
caso('4.1.3 eco, código 5 y ping')(lambda: protocolo(lambda c: (c.marco(1, b'Hello'), c.marco(5), c.marco(9)), antes=[(1, b'Hello')]))

caso('5.1 ping fragmentado')(lambda: protocolo(lambda c: (c.marco(9, b'frag1', fin=False), c.marco(0, b'frag2'))))
caso('5.2 pong fragmentado')(lambda: protocolo(lambda c: (c.marco(10, b'frag1', fin=False), c.marco(0, b'frag2'))))


def fragmentado(piezas, op=1, ping_en=None, partir=None):
    c = Cliente()
    for i, p in enumerate(piezas):
        if ping_en == i:
            c.marco(9, b'ping', partir=partir)
        c.marco(op if i == 0 else 0, p, fin=i == len(piezas) - 1, partir=partir)
    if ping_en is not None:
        m = c.leer()
        assert m[0] == 10, m
    m = c.leer()
    assert m[0] == op and m[2] == b''.join(piezas), m


caso('5.3 texto en dos')(lambda: fragmentado([b'frag1', b'frag2']))
caso('5.4 texto en dos partidos')(lambda: fragmentado([b'frag1', b'frag2'], partir=1))
caso('5.6 texto con ping en medio')(lambda: fragmentado([b'frag1', b'frag2'], ping_en=1))
caso('5.7 con ping en medio partido')(lambda: fragmentado([b'frag1', b'frag2'], ping_en=1, partir=1))
caso('5.8 binario con ping en medio')(lambda: fragmentado([b'\x00' * 5, b'\xff' * 5], op=2, ping_en=1))
caso('5.9 continuación sin empezar')(lambda: protocolo(lambda c: (c.marco(0, b'fragment1', fin=False), c.marco(1, b'fragment2'), c.marco(0, b'fragment3'))))
caso('5.12 continuación final sin empezar')(lambda: protocolo(lambda c: c.marco(0, b'non-continuation')))
caso('5.15 texto nuevo con otro a medias')(lambda: protocolo(lambda c: (c.marco(1, b'f1', fin=False), c.marco(0, b'f2'), c.marco(0, b'f3', fin=False), c.marco(1, b'f4')), antes=[(1, b'f1f2')]))
caso('5.18 dos textos sin fin')(lambda: protocolo(lambda c: (c.marco(1, b'f1', fin=False), c.marco(1, b'f2'))))
caso('5.19 fragmentos con pings')(lambda: fragmentado([b'f1', b'f2', b'f3', b'f4', b'f5'], ping_en=2))


def por_partes(c, b, por_octeto):
    if por_octeto:
        for i in range(len(b)):
            c.marco(1 if i == 0 else 0, b[i:i + 1], fin=i == len(b) - 1)
    else:
        c.marco(1, b)


def texto_valido(b, por_octeto=False):
    c = Cliente()
    por_partes(c, b, por_octeto)
    m = c.leer()
    assert m[0] == 1 and m[2] == b, m


def texto_invalido(b, por_octeto=False):
    protocolo(lambda c: por_partes(c, b, por_octeto), (1007,))


kosme = 'κόσμε'.encode()
roto = b'\xce\xba\xe1\xbd\xb9\xcf\x83\xce\xbc\xce\xb5\xed\xa0\x80\x65\x64\x69\x74\x65\x64'
caso('6.1.1 texto vacío')(lambda: texto_valido(b''))
caso('6.2.1 κόσμε')(lambda: texto_valido(kosme))
caso('6.2.3 κόσμε octeto a octeto')(lambda: texto_valido(kosme, True))
caso('6.2.4 κόσμε partido en dos')(lambda: fragmentado([kosme[:3], kosme[3:]]))
caso('6.3.1 inválido en medio')(lambda: texto_invalido(roto))
caso('6.3.2 inválido octeto a octeto')(lambda: texto_invalido(roto, True))


def falla_pronto(primero):
    c = Cliente()
    c.marco(1, primero, fin=False)
    m = c.leer(1)
    assert m and not isinstance(m, str) and m[0] == 8 and struct.unpack('!H', m[2][:2])[0] == 1007, ('no falla pronto', m)


caso('6.4.1 falla antes del fin')(lambda: falla_pronto(b'\xce\xba\xe1\xbd\xb9\xcf\x83\xce\xbc\xce\xb5\xf4\x90\x80\x80'))
caso('6.4.3 falla en el primer fragmento')(lambda: falla_pronto(b'\xce\xba\xe1\xbd\xb9\xcf\x83\xce\xbc\xce\xb5\xf4\x90\x80\x80\x65'))
caso('6.4.x prefijo imposible a medias (estricto)')(lambda: falla_pronto(b'\xce\xba\xf4\x90'))
for v in [b'\x00', b'\xc2\x80', b'\xe0\xa0\x80', b'\xf0\x90\x80\x80', b'\x7f', b'\xdf\xbf', b'\xef\xbf\xbf', b'\xf4\x8f\xbf\xbf', b'\xed\x9f\xbf', b'\xee\x80\x80', b'\xef\xbf\xbd']:
    caso(f'6.5-6.11 frontera válida {v.hex()}')(lambda v=v: texto_valido(v))
for v in [b'\xf8\x88\x80\x80\x80', b'\xfc\x84\x80\x80\x80\x80', b'\xf7\xbf\xbf\xbf', b'\xf4\x90\x80\x80', b'\x80', b'\xbf', b'\x80\xbf', b'\xc0 ', b'\xe0\x80 ', b'\xfe', b'\xff', b'\xfe\xfe\xff\xff', b'\xc0\xaf', b'\xe0\x80\xaf', b'\xf0\x80\x80\xaf', b'\xc1\xbf', b'\xe0\x9f\xbf', b'\xed\xa0\x80', b'\xed\xbf\xbf', b'\xed\xa0\x80\xed\xb0\x80', b'\xc0', b'\xe0\x80', b'\xf0\x80\x80']:
    caso(f'6.6-6.21 inválido {v.hex()}')(lambda v=v: texto_invalido(v))
    caso(f'6.6-6.21 inválido {v.hex()} octeto a octeto')(lambda v=v: texto_invalido(v, True))
caso('6.22 no caracteres U+FFFE/U+FFFF')(lambda: texto_valido(b'\xef\xbf\xbe\xef\xbf\xbf'))


def cierre(carga, esperado):
    c = Cliente()
    c.marco(8, carga)
    r = c.cierre()
    assert r is not None and not isinstance(r, str) and r[0] == esperado and r[1] in ('eof', 'reset'), r


caso('7.1.1 eco y cierre')(lambda: eco(1, b'Hello World'))


def cierre_doble():
    c = Cliente()
    c.marco(8, struct.pack('!H', 1000))
    c.marco(8, struct.pack('!H', 1000))
    r = c.cierre()
    assert r[0] == 1000 and r[1] in ('eof', 'reset'), r


def tras_cierre():
    c = Cliente()
    c.marco(8, struct.pack('!H', 1000))
    c.marco(1, b'tarde')
    r = c.cierre()
    assert r[0] == 1000 and r[1] in ('eof', 'reset'), r


caso('7.1.2 dos cierres')(cierre_doble)
caso('7.1.3 texto tras cierre')(tras_cierre)
caso('7.3.1 cierre vacío')(lambda: cierre(b'', 1005))
caso('7.3.2 cierre de un octeto')(lambda: cierre(b'\x03', 1002))
caso('7.3.3 cierre 1000')(lambda: cierre(struct.pack('!H', 1000), 1000))
caso('7.3.4 cierre con motivo')(lambda: cierre(struct.pack('!H', 1000) + b'Hello World!', 1000))
caso('7.3.5 motivo de 123')(lambda: cierre(struct.pack('!H', 1000) + b'*' * 123, 1000))
caso('7.3.6 motivo de 124')(lambda: cierre(struct.pack('!H', 1000) + b'*' * 124, 1002))
caso('7.5.1 motivo que no es UTF-8')(lambda: cierre(struct.pack('!H', 1000) + roto, 1007))
for codigo in [1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 3000, 3999, 4000, 4999]:
    caso(f'7.7 código válido {codigo}')(lambda codigo=codigo: cierre(struct.pack('!H', codigo), codigo))
for codigo in [0, 999, 1004, 1005, 1006, 1015, 1016, 1100, 2000, 2999, 5000, 65535]:
    caso(f'7.9 código inválido {codigo}')(lambda codigo=codigo: cierre(struct.pack('!H', codigo), 1002))
caso('7.13 sin máscara')(lambda: protocolo(lambda c: c.marco(1, b'hola', mascara=False)))

tiempos = {}


def grande(op, n, fragmento=None):
    t = time.time()
    carga = (b'BAsd7&jh23' * (n // 10 + 1))[:n]
    c = Cliente()
    if fragmento:
        piezas = [carga[i:i + fragmento] for i in range(0, n, fragmento)]
        for i, p in enumerate(piezas):
            c.marco(op if i == 0 else 0, p, fin=i == len(piezas) - 1)
    else:
        c.marco(op, carga)
    m = c.leer(60)
    assert m and m[0] == op and m[2] == carga, 'eco distinto'
    tiempos[f'{op}:{n >> 10}KiB:{fragmento}'] = round(time.time() - t, 3)


for i, n in enumerate([64 << 10, 256 << 10, 1 << 20, 4 << 20, 8 << 20, 16 << 20]):
    caso(f'9.1.{i+1} texto de {n >> 10} KiB')(lambda n=n: grande(1, n))
    caso(f'9.2.{i+1} binario de {n >> 10} KiB')(lambda n=n: grande(2, n))
for i, f in enumerate([64, 256, 1 << 10, 4 << 10, 16 << 10, 64 << 10, 256 << 10, 1 << 20, 4 << 20]):
    caso(f'9.3.{i+1} 4 MiB de texto en fragmentos de {f}')(lambda f=f: grande(1, 4 << 20, fragmento=f))
caso('9.x pasar el máximo da 1009')(lambda: protocolo(lambda c: c.marco(2, b'x' * ((16 << 20) + 1)), (1009,)))


def muchos():
    c = Cliente()
    t = time.time()
    for i in range(1000):
        c.marco(1, b'*' * 16)
    for i in range(1000):
        m = c.leer()
        assert m[0] == 1, m
    tiempos['1000 de 16'] = round(time.time() - t, 3)


caso('9.7.x mil mensajes pequeños')(muchos)
caso('10.1.1 texto de 65536 en marcos de 1300')(lambda: fragmentado([b'*' * 1300] * 50 + [b'*' * (65536 - 65000)]))

pasan = fallan = 0
solo = sys.argv[2] if len(sys.argv) > 2 else ''
for nombre, f in casos:
    if solo not in nombre:
        continue
    try:
        f()
        pasan += 1
    except Exception as e:
        fallan += 1
        print('FALLA', nombre, repr(e)[:300])
print(f'{pasan} pasan · {fallan} fallan')
print(tiempos)
