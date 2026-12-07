<?php
/**
 * bin/recolectar.php - El recolector sin Laravel (mismas clases y misma configuracion).
 * En Laravel se usa `php artisan eco:recolectar`.
 *
 *   php bin/recolectar.php --db /tmp/eco.sqlite [--segundos 30] [--quieto]
 */
require __DIR__ . '/../pruebas/arranque.php';

use App\EcoMonitor\Almacen;
use App\EcoMonitor\Recolector;

$op = getopt('', ['db:', 'segundos:', 'quieto']);
$pdo = new PDO('sqlite:' . ($op['db'] ?? '/tmp/ecomonitor.sqlite'));
$almacen = new Almacen($pdo);
$almacen->crearEsquema();
$inicio = microtime(true);
$bitacora = isset($op['quieto']) ? null : static function (string $origen, string $msg) use ($inicio): void {
    printf("[%6.2f] %-15s %s\n", microtime(true) - $inicio, $origen, $msg);
};
$r = Recolector::desdeConfiguracion(configuracion(), $almacen, $bitacora);
$r->ejecutar(isset($op['segundos']) ? (float) $op['segundos'] : INF);
