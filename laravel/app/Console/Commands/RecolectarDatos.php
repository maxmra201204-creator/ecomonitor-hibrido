<?php
/**
 * php artisan eco:recolectar [--segundos=0]
 *
 * Arranca el recolector con los dispositivos de config/ecomonitor.php y la conexion de base
 * de datos de Laravel. Con --segundos=0 corre hasta recibir Ctrl+C o SIGTERM.
 */
namespace App\Console\Commands;

use App\EcoMonitor\Almacen;
use App\EcoMonitor\Recolector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecolectarDatos extends Command
{
    protected $signature = 'eco:recolectar {--segundos=0 : Detenerse despues de N segundos (0 = sin limite)}';

    protected $description = 'Lee las estaciones seriales y las APIs de terceros al mismo tiempo y guarda las lecturas';

    public function handle(): int
    {
        $almacen = new Almacen(DB::connection()->getPdo());
        $inicio = microtime(true);
        $recolector = Recolector::desdeConfiguracion(config('ecomonitor'), $almacen,
            function (string $origen, string $mensaje) use ($inicio): void {
                $this->line(sprintf('[%7.2f] <info>%-15s</info> %s', microtime(true) - $inicio, $origen, $mensaje));
            });
        $segundos = (float) $this->option('segundos');
        $recolector->ejecutar($segundos > 0 ? $segundos : INF);
        return self::SUCCESS;
    }
}
