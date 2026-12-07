<?php
/**
 * config/ecomonitor.php - Dispositivos que atiende el recolector y umbrales de alerta.
 *
 * Para usar la API real de Open-Meteo en lugar de la simulada:
 *   ECO_API_AIRE_BASE=https://air-quality-api.open-meteo.com
 *   ECO_API_CLIMA_BASE=https://api.open-meteo.com
 */
$lat = env('ECO_LATITUD', '19.4326');      // Ciudad de Mexico
$lon = env('ECO_LONGITUD', '-99.1332');
$ubicacion = "latitude=$lat&longitude=$lon";

return [
    'seriales' => [
        [
            'id' => 'estacion-aire',
            'descripcion' => 'Estacion de calidad del aire (PM2.5, PM10, CO2)',
            'puerto' => env('ECO_PUERTO_AIRE', '/tmp/ttyAIRE'),
            'velocidad' => (int) env('ECO_BAUDIOS_AIRE', 9600),
            'periodo_ms' => 1000,
        ],
        [
            'id' => 'estacion-clima',
            'descripcion' => 'Estacion de temperatura y humedad',
            'puerto' => env('ECO_PUERTO_CLIMA', '/tmp/ttyCLIMA'),
            'velocidad' => (int) env('ECO_BAUDIOS_CLIMA', 19200),
            'periodo_ms' => 2000,
        ],
    ],

    'apis' => [
        [
            'id' => 'api-aire',
            'descripcion' => 'Calidad del aire de la ciudad (Open-Meteo)',
            'url' => env('ECO_API_AIRE_BASE', 'http://127.0.0.1:8081')
                . "/v1/air-quality?$ubicacion&current=pm2_5,pm10,nitrogen_dioxide,ozone",
            'mapa' => ['pm2_5' => 'pm25', 'pm10' => 'pm10', 'nitrogen_dioxide' => 'no2', 'ozone' => 'o3'],
            'periodo' => (float) env('ECO_API_PERIODO', 10),
            'timeout' => 5,
        ],
        [
            'id' => 'api-clima',
            'descripcion' => 'Clima exterior (Open-Meteo)',
            'url' => env('ECO_API_CLIMA_BASE', 'http://127.0.0.1:8081')
                . "/v1/forecast?$ubicacion&current=temperature_2m,relative_humidity_2m",
            'mapa' => ['temperature_2m' => 'temp', 'relative_humidity_2m' => 'hum'],
            'periodo' => (float) env('ECO_API_PERIODO', 10),
            'timeout' => 5,
        ],
    ],

    // Promedio movil de las ultimas N lecturas; la alerta se cierra al bajar al 90 % del aviso.
    // PM: el aviso es el limite de 24 h vigente de la NOM-025-SSA1-2021 (PM2.5 25, PM10 50 µg/m³).
    'ventana' => 5,
    'umbrales' => [
        'pm25' => ['aviso' => 25, 'critico' => 50],
        'pm10' => ['aviso' => 50, 'critico' => 100],
        'co2'  => ['aviso' => 1000, 'critico' => 1500],
        'temp' => ['aviso' => 30, 'critico' => 35],
    ],

    'retencion_horas' => 24,
];
