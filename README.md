# EcoMonitor Platform — interfaz híbrida (Laravel + Vue.js)

**CivicFlow Tech · SCC-1014 Lenguajes de Interfaz**

Plataforma de monitoreo ambiental que lee **varios dispositivos al mismo tiempo**:

| Dispositivo | Conexión | Variables |
|---|---|---|
| `estacion-aire` | Puerto serial, 9600 8N1 | PM2.5, PM10, CO₂ |
| `estacion-clima` | Puerto serial, 19200 8N1 | Temperatura, humedad |
| `api-aire` | API de terceros (formato Open-Meteo) | PM2.5, PM10, NO₂, O₃ |
| `api-clima` | API de terceros (formato Open-Meteo) | Temperatura, humedad |

Un solo proceso PHP (`php artisan eco:recolectar`) atiende los cuatro con un ciclo de eventos:
`stream_select()` sobre los puertos seriales y `curl_multi` para las peticiones HTTP, sin hilos
y sin bloquearse. Las lecturas se guardan en la base de datos de Laravel y un dashboard en
**Vue.js 3** las muestra en tiempo real (consulta la API cada 2 s).

```
estaciones seriales ──stream_select──┐
                                     ├──► Recolector ──► eco_lecturas / eco_alertas ──► API JSON ──► Vue.js
APIs de terceros ────curl_multi──────┘    (PHP CLI)        (SQLite o MySQL)            (Laravel)    (dashboard)
```

## Uso con Docker

```bash
docker compose up --build                          # http://localhost:8000
ECO_ESCENARIO=contingencia docker compose up       # PM2.5 y PM10 suben a los 60 s
```

La imagen se construye sobre un proyecto **Laravel 12** limpio y ejecuta todas las pruebas;
si alguna falla, la imagen no se construye.

Con estaciones reales por USB y la API real de Open-Meteo (no requiere clave):

```bash
docker compose --profile hardware up --build eco-hardware
```

## Uso sin Docker (solo el recolector)

Requiere PHP 8.2+ (pdo_sqlite, curl) y Python 3.

```bash
python3 simuladores/estacion.py --tipo aire  --puerto /tmp/ttyAIRE  --baudios 9600  &
python3 simuladores/estacion.py --tipo clima --puerto /tmp/ttyCLIMA --baudios 19200 &
python3 simuladores/api_terceros.py --puerto 8081 &
php bin/recolectar.php --db /tmp/eco.sqlite --segundos 30
make test        # 40 verificaciones en 10 escenarios
```

## Protocolo de las estaciones

Texto ASCII, una trama por línea, CRC-16/CCITT-FALSE de los bytes entre `$` y `*`:

| Recolector → estación | Estación → recolector |
|---|---|
| `$CFG,seq,periodo_ms` | `$OK,seq,id,modelo` y empieza a medir |
| `$PING,seq` | `$PONG,seq,id` |
| | `$MED,n,pm25=18.4,pm10=31.0,co2=612` (cada periodo) |
| | `$ERR,seq,CFG\|CMD\|CRC` |

## API

| Ruta | Contenido |
|---|---|
| `GET /` | Dashboard (Vue.js) |
| `GET /api/estado` | Dispositivos, último valor de cada variable por fuente, alertas activas |
| `GET /api/serie/{variable}?segundos=300` | Puntos por dispositivo |
| `GET /api/alertas?limite=20` | Historial de alertas |

## Estructura

```
laravel/app/EcoMonitor/     núcleo (sin dependencias de Laravel)
  PuertoSerial.php            stty + fopen no bloqueante
  Protocolo.php               tramas y CRC-16
  DispositivoSerial.php       CFG, PING, mediciones, reconexión, tiempo límite
  FuenteApi.php               HTTP con curl_multi, reintentos con espera creciente
  Recolector.php              ciclo de eventos híbrido
  Almacen.php, Umbrales.php, Panel.php
laravel/app/Console/Commands/RecolectarDatos.php    php artisan eco:recolectar
laravel/app/Http/Controllers/PanelController.php    dashboard y API JSON
laravel/resources/views/dashboard.blade.php         Vue.js 3
laravel/database/migrations/, config/ecomonitor.php, routes/web.php, tests/Feature/
simuladores/                 estaciones seriales (PTY) y API de terceros simuladas
pruebas/prueba_recolector.php
docker/                      arranque del contenedor y capturas del CI (Playwright)
```

El CI de GitHub Actions construye la imagen, levanta la plataforma, provoca una contingencia
y fallas, y sube las capturas del dashboard como artefacto `capturas-ecomonitor`.
