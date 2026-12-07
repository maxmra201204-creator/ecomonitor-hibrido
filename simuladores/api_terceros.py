"""api_terceros.py - API externa simulada con el mismo formato que Open-Meteo.

Sirve dos rutas, como las APIs publicas de Open-Meteo (que no piden clave):

    GET /v1/air-quality?latitude=..&longitude=..&current=pm2_5,pm10,nitrogen_dioxide,ozone
    GET /v1/forecast?latitude=..&longitude=..&current=temperature_2m,relative_humidity_2m

    -> {"latitude": 19.43, "longitude": -99.13, "current_units": {...},
        "current": {"time": "2026-12-07T15:00", "interval": 900, "pm2_5": 21.3, ...}}

Solo devuelve las variables pedidas en `current`. En produccion, EcoMonitor apunta a
https://air-quality-api.open-meteo.com y https://api.open-meteo.com sin cambiar codigo.

Opciones de prueba: --latencia ms (tarda en responder), --falla-en s / --recupera-en s
(responde HTTP 503 entre esos segundos).

    python3 simuladores/api_terceros.py --puerto 8081
"""
import argparse, json, random, threading, time
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

UNIDADES = {'pm2_5': 'μg/m³', 'pm10': 'μg/m³', 'nitrogen_dioxide': 'μg/m³', 'ozone': 'μg/m³',
            'temperature_2m': '°C', 'relative_humidity_2m': '%'}
RUTAS = {'/v1/air-quality': ['pm2_5', 'pm10', 'nitrogen_dioxide', 'ozone'],
         '/v1/forecast': ['temperature_2m', 'relative_humidity_2m']}
BASE = {'pm2_5': 24.0, 'pm10': 41.0, 'nitrogen_dioxide': 38.0, 'ozone': 62.0,
        'temperature_2m': 19.5, 'relative_humidity_2m': 52.0}


class Estado:
    def __init__(self, a):
        self.a = a
        self.inicio = time.monotonic()
        self.rnd = random.Random(a.semilla)
        self.valores = dict(BASE)
        self.peticiones = 0
        self.candado = threading.Lock()

    def falla(self):
        t = time.monotonic() - self.inicio
        return (self.a.falla_en is not None and t >= self.a.falla_en
                and (self.a.recupera_en is None or t < self.a.recupera_en))

    def leer(self, campos):
        with self.candado:
            self.peticiones += 1
            for k in self.valores:
                self.valores[k] += (BASE[k] - self.valores[k]) * 0.2 + self.rnd.gauss(0, BASE[k] * 0.02)
            return {c: round(self.valores[c], 1) for c in campos}


class Manejador(BaseHTTPRequestHandler):
    estado: Estado = None

    def responder(self, codigo, cuerpo):
        datos = json.dumps(cuerpo, ensure_ascii=False).encode()
        self.send_response(codigo)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(datos)))
        self.end_headers()
        self.wfile.write(datos)

    def do_GET(self):
        e = self.estado
        url = urlparse(self.path)
        q = parse_qs(url.query)
        if e.a.latencia:
            time.sleep(e.a.latencia / 1000)
        if url.path == '/salud':
            return self.responder(200, {'ok': True, 'peticiones': e.peticiones})
        if url.path not in RUTAS:
            return self.responder(404, {'error': True, 'reason': 'Not Found'})
        if e.falla():
            return self.responder(503, {'error': True, 'reason': 'Service temporarily unavailable'})
        pedidas = [c for c in q.get('current', [''])[0].split(',') if c]
        desconocidas = [c for c in pedidas if c not in RUTAS[url.path]]
        if not pedidas or desconocidas:
            return self.responder(400, {'error': True, 'reason': f'Cannot initialize variables {desconocidas}'})
        try:
            lat, lon = float(q['latitude'][0]), float(q['longitude'][0])
        except (KeyError, ValueError):
            return self.responder(400, {'error': True, 'reason': 'Parameter latitude and longitude required'})
        ahora = datetime.now(timezone.utc).replace(second=0, microsecond=0)
        ahora = ahora.replace(minute=ahora.minute - ahora.minute % 15)
        self.responder(200, {
            'latitude': lat, 'longitude': lon, 'generationtime_ms': 0.1, 'utc_offset_seconds': 0,
            'timezone': 'GMT', 'timezone_abbreviation': 'GMT',
            'current_units': {'time': 'iso8601', 'interval': 'seconds', **{c: UNIDADES[c] for c in pedidas}},
            'current': {'time': ahora.strftime('%Y-%m-%dT%H:%M'), 'interval': 900, **e.leer(pedidas)},
        })

    def log_message(self, formato, *args):
        if self.estado.a.verbose:
            super().log_message(formato, *args)


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--puerto', type=int, default=8081)
    p.add_argument('--latencia', type=int, default=0, help='milisegundos')
    p.add_argument('--falla-en', dest='falla_en', type=float)
    p.add_argument('--recupera-en', dest='recupera_en', type=float)
    p.add_argument('--semilla', type=int, default=7)
    p.add_argument('--verbose', action='store_true')
    a = p.parse_args()
    Manejador.estado = Estado(a)
    srv = ThreadingHTTPServer(('0.0.0.0', a.puerto), Manejador)
    print(f'API de terceros simulada en http://127.0.0.1:{a.puerto}', flush=True)
    try:
        srv.serve_forever()
    except KeyboardInterrupt:
        pass


if __name__ == '__main__':
    main()
