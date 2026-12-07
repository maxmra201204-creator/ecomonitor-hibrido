#!/bin/sh
# Arranca todo en el contenedor: dispositivos simulados, recolector y servidor web.
#   SIMULADORES=0      no lanzar las estaciones ni la API simuladas (hardware y API reales)
#   ECO_ESCENARIO=contingencia ECO_INICIO=40   la estacion de aire sube PM2.5/PM10 a los 40 s
set -e
cd /opt/ecomonitor
php artisan migrate --force

if [ "${SIMULADORES:-1}" = "1" ]; then
  python3 simuladores/estacion.py --tipo aire  --puerto /tmp/ttyAIRE  --baudios 9600 \
          --escenario "${ECO_ESCENARIO:-normal}" --inicio "${ECO_INICIO:-60}" &
  python3 simuladores/estacion.py --tipo clima --puerto /tmp/ttyCLIMA --baudios 19200 &
  python3 simuladores/api_terceros.py --puerto 8081 --latencia "${ECO_API_LATENCIA:-300}" &
  sleep 1
fi

php artisan eco:recolectar &
PHP_CLI_SERVER_WORKERS=4 exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
