"""estacion.py - Estacion de monitoreo ambiental simulada en un puerto serial virtual.

Crea un par de pseudoterminales (PTY). El recolector PHP abre el extremo "esclavo" como
si fuera un puerto fisico (/dev/ttyUSB0); este script es el equipo del otro extremo.
Un enlace simbolico le da al puerto un nombre fijo:

    python3 simuladores/estacion.py --tipo aire  --puerto /tmp/ttyAIRE  --baudios 9600
    python3 simuladores/estacion.py --tipo clima --puerto /tmp/ttyCLIMA --baudios 19200

Como un equipo real, la estacion solo entiende al recolector si el puerto tiene su formato
(<baudios> 8N1, modo raw). Si no, contesta $ERR,<seq>,CFG.

Protocolo (texto ASCII, una trama por linea, CRC-16/CCITT-FALSE de los bytes entre $ y *):

    Recolector -> estacion            Estacion -> recolector
    $CFG,seq,periodo_ms               $OK,seq,id,modelo     y empieza a medir
    $PING,seq                         $PONG,seq,id
                                      $MED,n,var=valor,...  cada periodo_ms
                                      $ERR,seq,CFG|CMD|CRC

    aire:  $MED,n,pm25=18.4,pm10=31.0,co2=612
    clima: $MED,n,temp=22.6,hum=46.1

Opciones de prueba: --ruido p (cambia un bit de una trama con probabilidad p),
--escenario contingencia (PM2.5 y PM10 suben despues de --inicio s), --silencio-en s
(deja de enviar mediciones, el puerto sigue abierto), --muere-en s (termina: el puerto
desaparece, como un cable desconectado).
"""
import argparse, json, math, os, pty, random, select, signal, sys, termios, time

BAUDIOS = {9600: termios.B9600, 19200: termios.B19200, 38400: termios.B38400, 57600: termios.B57600,
           115200: termios.B115200}
MODELOS = {'aire': 'PMS-CO2 v2.1', 'clima': 'THS-20 v1.4'}


def crc16(datos: bytes) -> int:
    crc = 0xFFFF
    for b in datos:
        crc ^= b << 8
        for _ in range(8):
            crc = ((crc << 1) ^ 0x1021) & 0xFFFF if crc & 0x8000 else (crc << 1) & 0xFFFF
    return crc


def trama(*campos) -> bytes:
    cuerpo = ','.join(str(c) for c in campos).encode('ascii')
    return b'$' + cuerpo + b'*' + f'{crc16(cuerpo):04X}'.encode() + b'\r\n'


def analizar(linea: bytes):
    linea = linea.strip()
    if not linea.startswith(b'$') or b'*' not in linea:
        return None
    cuerpo, _, crc = linea[1:].rpartition(b'*')
    try:
        if len(crc) != 4 or int(crc, 16) != crc16(cuerpo):
            return None
        return cuerpo.decode('ascii').split(',')
    except ValueError:
        return None


class Estacion:
    def __init__(self, a):
        self.a = a
        self.rnd = random.Random(a.semilla)
        self.inicio = time.monotonic()
        self.periodo = None              # None = aun no configurada: no mide
        self.proxima = 0.0
        self.n = 0
        self.estado = {'pm25': 18.0, 'pm10': 32.0, 'co2': 620.0, 'temp': 22.5, 'hum': 46.0}
        self.bitacora = open(a.bitacora, 'a') if a.bitacora else None
        self.maestro, self.esclavo = pty.openpty()
        nombre = os.ttyname(self.esclavo)
        if os.path.lexists(a.puerto):
            os.remove(a.puerto)
        os.symlink(nombre, a.puerto)
        self.registrar('inicio', puerto=a.puerto, pty=nombre)

    def registrar(self, evento, **datos):
        if self.bitacora:
            datos.update(t=round(time.monotonic() - self.inicio, 3), evento=evento)
            self.bitacora.write(json.dumps(datos) + '\n')
            self.bitacora.flush()

    def configuracion_correcta(self):
        """Lee la configuracion que el recolector le dio al puerto (termios del esclavo)."""
        iflag, oflag, cflag, lflag, ispeed, ospeed, cc = termios.tcgetattr(self.esclavo)
        return (ospeed == BAUDIOS[self.a.baudios] and cflag & termios.CSIZE == termios.CS8
                and not cflag & termios.PARENB and not cflag & termios.CSTOPB
                and not lflag & termios.ICANON and not lflag & termios.ECHO)

    def enviar(self, datos: bytes, tipo: str):
        enviado = bytearray(datos)
        if self.a.ruido and self.rnd.random() < self.a.ruido:
            i = self.rnd.randrange(1, len(enviado) - 2)
            enviado[i] ^= 1 << self.rnd.randrange(7)
            if enviado[i] in (0x0A, 0x0D):       # sin fines de linea falsos: una trama danada = 1 error
                enviado[i] ^= 0x40
            self.registrar('corrupta', tipo=tipo)
        os.write(self.maestro, bytes(enviado))
        self.registrar('enviada', tipo=tipo, trama=datos.decode().strip())

    def medir(self):
        t = time.monotonic() - self.inicio
        e, r = self.estado, self.rnd
        sube = 0.0
        if self.a.escenario == 'contingencia' and t >= self.a.inicio_evento:
            sube = min(1.0, (t - self.a.inicio_evento) / 6.0)
        if self.a.tipo == 'aire':
            e['pm25'] += (18.0 + 55.0 * sube - e['pm25']) * 0.3 + r.gauss(0, 1.2)
            e['pm10'] += (32.0 + 90.0 * sube - e['pm10']) * 0.3 + r.gauss(0, 2.0)
            e['co2'] += (620.0 - e['co2']) * 0.1 + r.gauss(0, 12)
            return [f"pm25={max(e['pm25'], 0):.1f}", f"pm10={max(e['pm10'], 0):.1f}", f"co2={e['co2']:.0f}"]
        base_t = 22.5 + 1.5 * math.sin(t / 60.0)
        e['temp'] += (base_t - e['temp']) * 0.2 + r.gauss(0, 0.05)
        e['hum'] += (46.0 - e['hum']) * 0.1 + r.gauss(0, 0.3)
        return [f"temp={e['temp']:.2f}", f"hum={min(max(e['hum'], 0), 100):.1f}"]

    def atender(self, campos):
        tipo, seq = campos[0], campos[1] if len(campos) > 1 else '0'
        if not self.configuracion_correcta():
            self.enviar(trama('ERR', seq, 'CFG'), 'ERR')
            return
        if tipo == 'CFG' and len(campos) == 3 and campos[2].isdigit() and 100 <= int(campos[2]) <= 60000:
            self.periodo = int(campos[2]) / 1000.0
            self.proxima = time.monotonic()
            self.enviar(trama('OK', seq, self.a.id, MODELOS[self.a.tipo]), 'OK')
        elif tipo == 'PING':
            self.enviar(trama('PONG', seq, self.a.id), 'PONG')
        else:
            self.enviar(trama('ERR', seq, 'CMD'), 'ERR')

    def ciclo(self):
        bufer = b''
        while True:
            t = time.monotonic() - self.inicio
            if self.a.muere_en is not None and t >= self.a.muere_en:
                self.registrar('muere')
                return
            listos, _, _ = select.select([self.maestro], [], [], 0.02)
            if listos:
                try:
                    bufer += os.read(self.maestro, 4096)
                except OSError:
                    bufer = b''              # el recolector cerro el puerto: seguir esperando
                while b'\n' in bufer:
                    linea, bufer = bufer.split(b'\n', 1)
                    campos = analizar(linea)
                    if campos is None:
                        self.enviar(trama('ERR', 0, 'CRC'), 'ERR')
                    else:
                        self.registrar('recibida', campos=campos)
                        self.atender(campos)
            silencio = self.a.silencio_en is not None and t >= self.a.silencio_en
            if self.periodo and not silencio and time.monotonic() >= self.proxima:
                self.n += 1
                self.enviar(trama('MED', self.n, *self.medir()), 'MED')
                self.proxima += self.periodo


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--tipo', choices=['aire', 'clima'], required=True)
    p.add_argument('--puerto', required=True)
    p.add_argument('--baudios', type=int, choices=sorted(BAUDIOS), default=9600)
    p.add_argument('--id', default=None)
    p.add_argument('--semilla', type=int, default=1)
    p.add_argument('--ruido', type=float, default=0.0)
    p.add_argument('--escenario', choices=['normal', 'contingencia'], default='normal')
    p.add_argument('--inicio', dest='inicio_evento', type=float, default=5.0)
    p.add_argument('--silencio-en', dest='silencio_en', type=float)
    p.add_argument('--muere-en', dest='muere_en', type=float)
    p.add_argument('--bitacora')
    a = p.parse_args()
    a.id = a.id or ('EST-AIRE-01' if a.tipo == 'aire' else 'EST-CLIMA-01')
    est = Estacion(a)
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    print(f'Estacion {a.id} ({a.tipo}) lista en {a.puerto} a {a.baudios} 8N1', flush=True)
    try:
        est.ciclo()
    finally:
        if os.path.islink(a.puerto):
            os.remove(a.puerto)


if __name__ == '__main__':
    main()
