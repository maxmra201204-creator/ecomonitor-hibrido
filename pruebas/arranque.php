<?php
/**
 * Carga las clases App\EcoMonitor\* sin Composer (fuera de Laravel) y la configuracion.
 * Funciona en el repositorio (laravel/app) y dentro de la imagen Docker (app/).
 */
$base = is_dir(__DIR__ . '/../laravel/app') ? __DIR__ . '/../laravel' : __DIR__ . '/..';
define('ECO_BASE', realpath($base));

if (file_exists(ECO_BASE . '/vendor/autoload.php')) {
    require ECO_BASE . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $clase): void {
        if (str_starts_with($clase, 'App\\')) {
            $f = ECO_BASE . '/app/' . str_replace('\\', '/', substr($clase, 4)) . '.php';
            if (is_file($f)) {
                require $f;
            }
        }
    });
}

if (!function_exists('env')) {
    function env(string $clave, mixed $omision = null): mixed
    {
        $v = getenv($clave);
        return $v === false ? $omision : $v;
    }
}

function configuracion(): array
{
    return require ECO_BASE . '/config/ecomonitor.php';
}
