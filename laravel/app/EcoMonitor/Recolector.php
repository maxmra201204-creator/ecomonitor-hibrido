<?php
/**
 * Recolector.php - Atiende todos los dispositivos a la vez en un solo proceso.
 *
 * Tecnica hibrida: un ciclo de eventos que combina
 *   - stream_select() sobre los puertos seriales (E/S de dispositivos fisicos), y
 *   - curl_multi sobre las peticiones HTTP a las APIs de terceros (E/S de red),
 * sin hilos y sin bloquear: ninguna fuente lenta detiene a las demas. Cada vuelta dura
 * como maximo 100 ms (el tiempo limite de stream_select).
 *
 *   while (activo) {
 *       tick() de cada dispositivo     abrir/reabrir puertos, CFG, PING, lanzar peticiones HTTP
 *       stream_select(puertos, 100 ms) esperar bytes de cualquier puerto
 *       alLeer() de los puertos listos tramas -> lecturas
 *       curl_multi_exec()              avanzar las peticiones HTTP; procesar las terminadas
 *       guardar lecturas, evaluar umbrales, publicar el estado de los dispositivos (cada 1 s)
 *   }
 */
namespace App\EcoMonitor;

final class Recolector
{
    private bool $activo = true;
    private \CurlMultiHandle $multi;
    /** @var list<DispositivoSerial> */
    private array $seriales = [];
    /** @var list<FuenteApi> */
    private array $apis = [];
    /** @var callable */
    private $bitacora;

    public int $vueltas = 0;
    public float $vueltaMaxMs = 0.0;
    public int $lecturasGuardadas = 0;

    /**
     * @param list<Dispositivo> $dispositivos
     * @param callable(string, string): void|null $bitacora (origen, mensaje)
     */
    public function __construct(
        private readonly array $dispositivos,
        private readonly Almacen $almacen,
        private readonly Umbrales $umbrales,
        ?callable $bitacora = null,
        private readonly float $retencionHoras = 24.0,
    ) {
        $this->bitacora = $bitacora ?? static function (string $o, string $m): void {};
        foreach ($dispositivos as $d) {
            $d->bitacora = $this->bitacora;
            if ($d instanceof DispositivoSerial) {
                $this->seriales[] = $d;
            } elseif ($d instanceof FuenteApi) {
                $this->apis[] = $d;
            }
        }
        $this->multi = curl_multi_init();
    }

    public function detener(): void
    {
        $this->activo = false;
    }

    /** Ejecuta el ciclo durante $segundos (INF = hasta recibir SIGINT o SIGTERM). */
    public function ejecutar(float $segundos = INF): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, fn () => $this->detener());
            pcntl_signal(SIGTERM, fn () => $this->detener());
        }
        $fin = microtime(true) + $segundos;
        $proximoGuardado = 0.0;
        $proximaPurga = microtime(true) + 60;
        ($this->bitacora)('recolector', sprintf('inicio: %d puertos seriales, %d APIs',
            count($this->seriales), count($this->apis)));

        while ($this->activo && microtime(true) < $fin) {
            $t0 = microtime(true);
            $lecturas = [];

            foreach ($this->seriales as $d) {
                $d->tick($t0);
            }
            foreach ($this->apis as $d) {
                $d->tick($t0, $this->multi);
            }

            // 1) dispositivos fisicos: esperar hasta 100 ms a que cualquier puerto tenga bytes
            $leer = [];
            $porFlujo = [];
            foreach ($this->seriales as $d) {
                if (($f = $d->flujo()) !== null) {
                    $leer[] = $f;
                    $porFlujo[(int) $f] = $d;
                }
            }
            if ($leer !== []) {
                $nada = null;
                $listos = @stream_select($leer, $nada, $nada, 0, 100_000);
                if ($listos > 0) {
                    $ahora = microtime(true);
                    foreach ($leer as $f) {
                        array_push($lecturas, ...$porFlujo[(int) $f]->alLeer($ahora));
                    }
                }
            } else {
                usleep(100_000);
            }

            // 2) APIs de terceros: avanzar las transferencias sin esperar
            do {
                $estado = curl_multi_exec($this->multi, $corriendo);
            } while ($estado === CURLM_CALL_MULTI_PERFORM);
            while (($info = curl_multi_info_read($this->multi)) !== false) {
                foreach ($this->apis as $d) {
                    if ($d->peticion() === $info['handle']) {
                        array_push($lecturas, ...$d->terminada($this->multi, $info['result'], microtime(true)));
                    }
                }
            }

            // 3) guardar, evaluar umbrales y publicar el estado
            if ($lecturas !== []) {
                $this->almacen->guardarLecturas($lecturas);
                $this->lecturasGuardadas += count($lecturas);
                foreach ($this->umbrales->evaluar($lecturas, $this->almacen) as $cambio) {
                    ($this->bitacora)('umbrales', $cambio);
                }
            }
            $ahora = microtime(true);
            if ($ahora >= $proximoGuardado) {
                $this->almacen->actualizarDispositivos($this->dispositivos, $ahora);
                $proximoGuardado = $ahora + 1.0;
            }
            if ($ahora >= $proximaPurga) {
                $this->almacen->purgar($ahora - $this->retencionHoras * 3600);
                $proximaPurga = $ahora + 60;
            }
            $this->vueltas++;
            $this->vueltaMaxMs = max($this->vueltaMaxMs, ($ahora - $t0) * 1000);
        }
        foreach ($this->seriales as $d) {
            $d->cerrar();
        }
        foreach ($this->apis as $d) {
            $d->cancelar($this->multi);
        }
        $this->almacen->actualizarDispositivos($this->dispositivos, microtime(true));
        ($this->bitacora)('recolector', sprintf('fin: %d vueltas, %d lecturas guardadas, vuelta mas larga %.1f ms',
            $this->vueltas, $this->lecturasGuardadas, $this->vueltaMaxMs));
    }

    /** @return list<Dispositivo> */
    public function dispositivos(): array
    {
        return $this->dispositivos;
    }

    /**
     * Arma el recolector a partir de la configuracion (config/ecomonitor.php).
     * @param array<string, mixed> $cfg
     */
    public static function desdeConfiguracion(array $cfg, Almacen $almacen, ?callable $bitacora = null): self
    {
        $dispositivos = [];
        foreach ($cfg['seriales'] ?? [] as $s) {
            $puerto = new PuertoSerial($s['puerto'], (int) $s['velocidad'], (int) ($s['bits_datos'] ?? 8),
                $s['paridad'] ?? 'N', (int) ($s['bits_parada'] ?? 1));
            $dispositivos[] = new DispositivoSerial($s['id'], $s['descripcion'], $puerto, (int) ($s['periodo_ms'] ?? 1000));
        }
        foreach ($cfg['apis'] ?? [] as $a) {
            $dispositivos[] = new FuenteApi($a['id'], $a['descripcion'], $a['url'], $a['mapa'],
                (float) ($a['periodo'] ?? 10), (float) ($a['timeout'] ?? 5));
        }
        return new self($dispositivos, $almacen, new Umbrales($cfg['umbrales'] ?? [], (int) ($cfg['ventana'] ?? 5)),
            $bitacora, (float) ($cfg['retencion_horas'] ?? 24));
    }
}
