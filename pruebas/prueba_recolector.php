<?php
/**
 * prueba_recolector.php - Pruebas funcionales: el recolector contra dispositivos simulados.
 *
 * Cada escenario levanta estaciones seriales (PTY) y la API simulada, ejecuta el recolector
 * unos segundos y revisa lo que quedo en la base de datos y en el estado de los dispositivos.
 *
 *   php pruebas/prueba_recolector.php            todos los escenarios
 *   php pruebas/prueba_recolector.php ruido      solo los que contienen "ruido"
 */
require __DIR__ . '/arranque.php';

use App\EcoMonitor\{Almacen, DispositivoSerial, FuenteApi, Panel, Protocolo, PuertoSerial, Recolector, Umbrales};

$SIM = dirname(__DIR__) . '/simuladores';
$filtro = $argv[1] ?? '';
$ok = 0;
$fallas = 0;
$procesos = [];

function lanzar(array $cmd): mixed
{
    global $procesos;
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tuberias);
    $procesos[] = $p;
    return $p;
}

function parar($p): void
{
    if (is_resource($p) && proc_get_status($p)['running']) {
        proc_terminate($p);
        for ($i = 0; $i < 50 && proc_get_status($p)['running']; $i++) {
            usleep(20_000);
        }
    }
}

function esperarRuta(string $ruta): void
{
    for ($i = 0; $i < 100 && !file_exists($ruta); $i++) {
        usleep(20_000);
    }
}

function estacion(string $tipo, string $puerto, int $baudios, array $extra = []): mixed
{
    global $SIM;
    @unlink($puerto);
    $p = lanzar(array_merge(['python3', "$SIM/estacion.py", '--tipo', $tipo, '--puerto', $puerto, '--baudios', (string) $baudios], $extra));
    esperarRuta($puerto);
    return $p;
}

function api(int $puerto, array $extra = []): mixed
{
    global $SIM;
    $p = lanzar(array_merge(['python3', "$SIM/api_terceros.py", '--puerto', (string) $puerto], $extra));
    for ($i = 0; $i < 100 && @file_get_contents("http://127.0.0.1:$puerto/salud") === false; $i++) {
        usleep(30_000);
    }
    return $p;
}

function almacenNuevo(): Almacen
{
    $db = tempnam(sys_get_temp_dir(), 'eco') . '.sqlite';
    $a = new Almacen(new PDO("sqlite:$db"));
    $a->crearEsquema();
    return $a;
}

function aire(string $ruta = '/tmp/ttyT_AIRE', int $baudios = 9600): DispositivoSerial
{
    return new DispositivoSerial('estacion-aire', 'aire', new PuertoSerial($ruta, $baudios), 1000);
}

function clima(string $ruta = '/tmp/ttyT_CLIMA', int $baudios = 19200, int $periodo = 1000): DispositivoSerial
{
    return new DispositivoSerial('estacion-clima', 'clima', new PuertoSerial($ruta, $baudios), $periodo);
}

function apiAire(int $puerto, float $periodo = 1.0): FuenteApi
{
    return new FuenteApi('api-aire', 'aire ciudad',
        "http://127.0.0.1:$puerto/v1/air-quality?latitude=19.43&longitude=-99.13&current=pm2_5,pm10,nitrogen_dioxide,ozone",
        ['pm2_5' => 'pm25', 'pm10' => 'pm10', 'nitrogen_dioxide' => 'no2', 'ozone' => 'o3'], $periodo, 5.0);
}

function apiClima(int $puerto, float $periodo = 1.0): FuenteApi
{
    return new FuenteApi('api-clima', 'clima ciudad',
        "http://127.0.0.1:$puerto/v1/forecast?latitude=19.43&longitude=-99.13&current=temperature_2m,relative_humidity_2m",
        ['temperature_2m' => 'temp', 'relative_humidity_2m' => 'hum'], $periodo, 5.0);
}

function umbrales(): Umbrales
{
    return new Umbrales(configuracion()['umbrales'], configuracion()['ventana']);
}

/** @return list<array> */
function filas(Almacen $a, string $sql, array $p = []): array
{
    $st = $a->pdo()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function escenario(string $nombre, callable $f): void
{
    global $filtro, $ok, $fallas, $procesos;
    if ($filtro !== '' && !str_contains($nombre, $filtro)) {
        return;
    }
    echo "\n== $nombre\n";
    $t = microtime(true);
    try {
        $f();
    } catch (Throwable $e) {
        $fallas++;
        echo "   ERROR: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    } finally {
        foreach ($procesos as $p) {
            parar($p);
        }
        $procesos = [];
    }
    printf("   (%.1f s)\n", microtime(true) - $t);
}

function revisar(bool $cond, string $que): void
{
    global $ok, $fallas;
    if ($cond) {
        $ok++;
        echo "   ok    $que\n";
    } else {
        $fallas++;
        echo "   FALLA $que\n";
    }
}

/** Mayor separacion (s) entre lecturas consecutivas de una variable de un dispositivo. */
function huecoMaximo(Almacen $a, string $disp, string $var): float
{
    $ts = array_column(filas($a, 'SELECT ts FROM eco_lecturas WHERE dispositivo=? AND variable=? ORDER BY ts', [$disp, $var]), 'ts');
    $max = 0.0;
    for ($i = 1; $i < count($ts); $i++) {
        $max = max($max, $ts[$i] - $ts[$i - 1]);
    }
    return $max;
}

// ---------------------------------------------------------------------------------------
escenario('protocolo: CRC-16/CCITT-FALSE y tramas', function () {
    revisar(Protocolo::crc16('123456789') === 0x29B1, 'CRC de "123456789" = 0x29B1 (valor de referencia)');
    $t = Protocolo::armar('MED', '7', 'pm25=18.4', 'pm10=31.0');
    revisar(Protocolo::analizar($t) === ['MED', '7', 'pm25=18.4', 'pm10=31.0'], "trama valida: " . trim($t));
    $danada = $t;
    $danada[6] = '9';
    revisar(Protocolo::analizar($danada) === null, 'un byte cambiado -> trama rechazada');
    revisar(Protocolo::analizar("basura\x01\x02" . $t) !== null, 'basura antes de la trama -> se recupera desde el ultimo $');
});

escenario('simultaneidad: 2 puertos seriales + 2 APIs (API lenta, 1.5 s por respuesta)', function () {
    estacion('aire', '/tmp/ttyT_AIRE', 9600);
    estacion('clima', '/tmp/ttyT_CLIMA', 19200);
    api(18081, ['--latencia', '1500']);
    $a = almacenNuevo();
    $r = new Recolector([aire(), clima(), apiAire(18081, 1.0), apiClima(18081, 1.0)], $a, umbrales());
    $r->ejecutar(8.0);
    foreach ($r->dispositivos() as $d) {
        revisar($d->estado === 'en_linea', "{$d->id}: en_linea ({$d->detalle})");
    }
    $c = [];
    foreach (filas($a, 'SELECT dispositivo, variable, COUNT(*) n FROM eco_lecturas GROUP BY 1, 2') as $f) {
        $c["{$f['dispositivo']}.{$f['variable']}"] = (int) $f['n'];
    }
    revisar(($c['estacion-aire.pm25'] ?? 0) >= 7, 'estacion-aire: ' . ($c['estacion-aire.pm25'] ?? 0) . ' mediciones de PM2.5 en 8 s (1 por segundo)');
    revisar(($c['estacion-clima.temp'] ?? 0) >= 7, 'estacion-clima: ' . ($c['estacion-clima.temp'] ?? 0) . ' mediciones de temperatura en 8 s');
    revisar(($c['api-aire.pm25'] ?? 0) >= 2 && ($c['api-clima.temp'] ?? 0) >= 2,
        sprintf('APIs: %d respuestas de aire y %d de clima', $c['api-aire.pm25'] ?? 0, $c['api-clima.temp'] ?? 0));
    $hueco = huecoMaximo($a, 'estacion-aire', 'pm25');
    revisar($hueco < 1.3, sprintf('mientras la API tarda 1.5 s, la estacion de aire sigue llegando cada %.2f s como maximo', $hueco));
    revisar($r->vueltaMaxMs < 250, sprintf('ninguna vuelta del ciclo se bloquea: la mas larga duro %.1f ms', $r->vueltaMaxMs));
    $api = $r->dispositivos()[2];
    revisar($api->latenciaMs >= 1500, "latencia medida de la API: {$api->latenciaMs} ms");
    $p = (new Panel($a->pdo()))->estado(microtime(true));
    $pm25 = array_values(array_filter($p['variables'], fn ($v) => $v['clave'] === 'pm25'))[0];
    revisar(count($pm25['fuentes']) === 2, 'el panel muestra PM2.5 de 2 fuentes: ' . implode(' y ', array_column($pm25['fuentes'], 'dispositivo')));
});

escenario('ruido en la linea: 30 % de tramas con un bit cambiado', function () {
    $bit = tempnam(sys_get_temp_dir(), 'bit');
    estacion('aire', '/tmp/ttyT_AIRE', 9600, ['--ruido', '0.3', '--semilla', '5', '--bitacora', $bit]);
    $a = almacenNuevo();
    $d = aire();
    (new Recolector([$d], $a, umbrales()))->ejecutar(10.0);
    usleep(200_000);
    // la estacion sigue enviando unos milisegundos despues de que el recolector cierra el puerto:
    // se comparan solo las primeras N tramas enviadas, N = las que el recolector recibio
    $danadas = [];
    $marca = false;
    foreach (file($bit) as $l) {
        $e = json_decode($l, true);
        if ($e['evento'] === 'corrupta') {
            $marca = true;
        } elseif ($e['evento'] === 'enviada') {
            $danadas[] = $marca;
            $marca = false;
        }
    }
    $recibidas = $d->tramasOk + $d->erroresCrc;
    $corruptas = count(array_filter(array_slice($danadas, 0, $recibidas)));
    revisar($corruptas > 0, sprintf('la estacion danio %d de las %d tramas que recibio el recolector', $corruptas, $recibidas));
    revisar($d->erroresCrc === $corruptas, "el recolector detecto las $d->erroresCrc por CRC: todas");
    $malas = filas($a, "SELECT COUNT(*) n FROM eco_lecturas WHERE (variable='pm25' AND (valor<5 OR valor>40)) OR (variable='co2' AND (valor<500 OR valor>750))")[0]['n'];
    revisar((int) $malas === 0, 'ningun valor alterado llego a la base de datos');
});

escenario('formato incorrecto: la estacion de clima espera 19200 y el puerto se abre a 9600', function () {
    estacion('aire', '/tmp/ttyT_AIRE', 9600);
    estacion('clima', '/tmp/ttyT_CLIMA', 19200);
    $a = almacenNuevo();
    $c = clima('/tmp/ttyT_CLIMA', 9600);
    $r = new Recolector([aire(), $c], $a, umbrales());
    $r->ejecutar(3.0);
    revisar($c->estado === 'error_config', "estacion-clima: {$c->estado} ({$c->detalle})");
    revisar($c->lecturas === 0, 'no se guardo ninguna lectura de clima');
    revisar($r->dispositivos()[0]->estado === 'en_linea' && $r->dispositivos()[0]->lecturas > 0,
        'la estacion de aire sigue funcionando: ' . $r->dispositivos()[0]->lecturas . ' lecturas');
});

escenario('silencio: la estacion de clima deja de medir a los 3 s (puerto abierto)', function () {
    estacion('aire', '/tmp/ttyT_AIRE', 9600);
    estacion('clima', '/tmp/ttyT_CLIMA', 19200, ['--silencio-en', '3']);
    $a = almacenNuevo();
    $c = clima();
    $r = new Recolector([aire(), $c], $a, umbrales());
    $r->ejecutar(8.0);
    revisar($c->estado === 'sin_respuesta', "estacion-clima: {$c->estado} ({$c->detalle})");
    $ultimaClima = (float) filas($a, "SELECT MAX(ts) t FROM eco_lecturas WHERE dispositivo='estacion-clima'")[0]['t'];
    $despues = (int) filas($a, "SELECT COUNT(*) n FROM eco_lecturas WHERE dispositivo='estacion-aire' AND variable='pm25' AND ts > ?", [$ultimaClima])[0]['n'];
    revisar($despues >= 4, "despues del silencio de clima llegaron $despues mediciones mas de aire");
});

escenario('desconexion y reconexion: la estacion de aire desaparece a los 3 s y vuelve a los 6 s', function () {
    $p = estacion('aire', '/tmp/ttyT_AIRE', 9600, ['--muere-en', '3']);
    estacion('clima', '/tmp/ttyT_CLIMA', 19200);
    $a = almacenNuevo();
    $d = aire();
    $estados = [];
    $r = new Recolector([$d, clima()], $a, umbrales(), function (string $o, string $m) use (&$estados) {
        if ($o === 'estacion-aire' && str_starts_with($m, 'estado')) {
            $estados[] = $m;
        }
    });
    // relanzar la estacion a los 6 s, mientras el recolector corre (otro proceso)
    $relanzar = lanzar(['sh', '-c', 'sleep 6; exec python3 ' . escapeshellarg($GLOBALS['SIM'] . '/estacion.py')
        . ' --tipo aire --puerto /tmp/ttyT_AIRE --baudios 9600']);
    $r->ejecutar(11.0);
    echo '   estados: ' . implode(' | ', array_map(fn ($e) => substr($e, 7), $estados)) . "\n";
    revisar(count(array_filter($estados, fn ($e) => str_contains($e, '-> desconectado'))) >= 1, 'se detecto la desconexion');
    revisar($d->estado === 'en_linea' && $d->reconexiones >= 1, "se reconecto solo: {$d->estado}, reconexiones={$d->reconexiones}");
    $clima = (int) filas($a, "SELECT COUNT(*) n FROM eco_lecturas WHERE dispositivo='estacion-clima' AND variable='temp'")[0]['n'];
    revisar($clima >= 10, "la estacion de clima no se interrumpio: $clima mediciones en 11 s");
});

escenario('API caida: responde 503 entre los 2 y 6 s', function () {
    estacion('aire', '/tmp/ttyT_AIRE', 9600);
    api(18082, ['--falla-en', '2', '--recupera-en', '6']);
    $a = almacenNuevo();
    $f = apiAire(18082, 1.0);
    $estados = [];
    $r = new Recolector([aire(), $f], $a, umbrales(), function (string $o, string $m) use (&$estados) {
        if ($o === 'api-aire' && str_starts_with($m, 'estado')) {
            $estados[] = substr($m, 7);
        }
    });
    $r->ejecutar(12.0);
    echo '   estados: ' . implode(' | ', $estados) . "\n";
    revisar(count(array_filter($estados, fn ($e) => str_contains($e, 'HTTP 503'))) >= 1, 'el error HTTP 503 quedo registrado');
    revisar(count(array_filter($estados, fn ($e) => str_contains($e, 'reintento en 2 s'))) >= 1, 'reintentos con espera creciente (1 s, 2 s, ...)');
    revisar($f->estado === 'en_linea', "la API se recupero: {$f->estado}");
    $hueco = huecoMaximo($a, 'estacion-aire', 'pm25');
    revisar($hueco < 1.3, sprintf('la estacion serial no se entero de la falla: hueco maximo %.2f s', $hueco));
});

escenario('contingencia: PM2.5 y PM10 suben a partir de los 2 s', function () {
    estacion('aire', '/tmp/ttyT_AIRE', 9600, ['--escenario', 'contingencia', '--inicio', '2']);
    $a = almacenNuevo();
    $avisos = [];
    $r = new Recolector([aire()], $a, umbrales(), function (string $o, string $m) use (&$avisos) {
        if ($o === 'umbrales') {
            $avisos[] = $m;
        }
    });
    $r->ejecutar(12.0);
    foreach ($avisos as $m) {
        echo "   $m\n";
    }
    $al = filas($a, 'SELECT variable, nivel, umbral, maximo, fin FROM eco_alertas ORDER BY id');
    $pm25 = array_values(array_filter($al, fn ($x) => $x['variable'] === 'pm25'));
    revisar(count($pm25) === 1, 'una sola alerta de PM2.5 (no una por lectura)');
    revisar(($pm25[0]['nivel'] ?? '') === 'critico' && $pm25[0]['fin'] === null,
        sprintf('la alerta de PM2.5 escalo a critico y sigue abierta (maximo %.1f µg/m³)', $pm25[0]['maximo'] ?? 0));
    revisar(count(array_filter($al, fn ($x) => $x['variable'] === 'pm10')) === 1, 'una alerta de PM10');
    revisar(count(array_filter($al, fn ($x) => $x['variable'] === 'co2')) === 0, 'sin alerta de CO2 (no subio)');
});

escenario('umbrales: promedio movil e histeresis', function () {
    $a = almacenNuevo();
    $u = new Umbrales(['pm25' => ['aviso' => 25, 'critico' => 50]], 5);
    // pico aislado de 40 (promedio 24), subida sostenida, meseta en 24 (abajo del aviso), bajada
    $serie = [20, 20, 20, 20, 40, 30, 30, 24, 24, 24, 24, 24, 20, 20];
    foreach ($serie as $t => $v) {
        $u->evaluar([new App\EcoMonitor\Lectura('x', 'pm25', $v, $t)], $a);
    }
    $al = filas($a, 'SELECT inicio, fin FROM eco_alertas');
    revisar(count($al) === 1, 'el pico aislado de 40 no abre alerta (promedio 24); la subida sostenida si: 1 alerta');
    revisar((int) $al[0]['inicio'] === 5, 'se abrio en t=5 (promedio de 5 lecturas = 26.0 >= 25)');
    revisar($al[0]['fin'] !== null && (int) $al[0]['fin'] === 13,
        'siguio abierta con el promedio en 24-25 y se cerro en t=13 (promedio 22.4 < 22.5): sin parpadeo');
});

escenario('panel: deteccion de recolector detenido', function () {
    $a = almacenNuevo();
    $a->actualizarDispositivos([aire()], 1000.0);
    $p = new Panel($a->pdo());
    revisar($p->estado(1005.0)['dispositivos'][0]['estado'] === 'iniciando', 'publicado hace 5 s: se muestra el estado real');
    revisar($p->estado(1011.0)['dispositivos'][0]['estado'] === 'recolector_detenido', 'publicado hace 11 s: recolector_detenido');
    try {
        $p->serie('xyz', 60, 1000.0);
        revisar(false, 'variable desconocida rechazada');
    } catch (InvalidArgumentException) {
        revisar(true, 'variable desconocida rechazada');
    }
});

printf("\n%d verificaciones correctas, %d fallas\n", $ok, $fallas);
exit($fallas === 0 ? 0 : 1);
