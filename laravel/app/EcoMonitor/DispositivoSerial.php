<?php
/**
 * DispositivoSerial.php - Estacion de medicion conectada por puerto serial.
 *
 * Protocolo (una trama por linea, CRC-16 de los bytes entre '$' y '*'):
 *
 *   Recolector -> estacion            Estacion -> recolector
 *   $CFG,seq,periodo_ms               $OK,seq,id,modelo       (empieza a medir)
 *   $PING,seq                         $PONG,seq,id
 *                                     $MED,n,var=valor,...    (cada periodo_ms, sin pedirlo)
 *                                     $ERR,seq,CFG|CMD|CRC
 *
 * La estacion solo contesta si el puerto tiene su formato (por ejemplo 19200 8N1); si no,
 * responde $ERR,seq,CFG y el dispositivo queda en estado error_config.
 */
namespace App\EcoMonitor;

use RuntimeException;

final class DispositivoSerial extends Dispositivo
{
    private int $seq = 0;
    private float $reintento = 0.0;        // proximo intento de abrir el puerto
    private float $ultimoCfg = 0.0;
    private float $ultimoPing = 0.0;
    /** @var array<int, float> seq => momento en que se envio el PING */
    private array $pings = [];
    public ?float $rttMs = null;
    private float $ultimaMedicion = 0.0;
    public int $erroresCrc = 0;
    public int $reconexiones = 0;

    public function __construct(
        string $id,
        string $descripcion,
        public readonly PuertoSerial $puerto,
        public readonly int $periodoMs = 1000,
        public readonly float $intervaloPing = 5.0,
    ) {
        parent::__construct($id, $descripcion, 'serial', 'local');
    }

    /** @return resource|null */
    public function flujo()
    {
        return $this->puerto->abierto() ? $this->puerto->manejador() : null;
    }

    private function enviar(string ...$campos): void
    {
        $this->puerto->escribir(Protocolo::armar(...$campos));
    }

    private function abrir(float $ahora): void
    {
        try {
            $this->puerto->abrir();
            $this->cambiarEstado('configurando', $this->puerto->formato());
            $this->enviar('CFG', (string) ++$this->seq, (string) $this->periodoMs);
            $this->ultimoCfg = $ahora;
        } catch (RuntimeException $e) {
            $this->puerto->cerrar();
            $this->cambiarEstado('desconectado', $e->getMessage());
            $this->reintento = $ahora + 3.0;
        }
    }

    private function perder(float $ahora, string $motivo): void
    {
        $this->puerto->cerrar();
        $this->reconexiones++;
        $this->cambiarEstado('desconectado', $motivo);
        $this->reintento = $ahora + 3.0;
    }

    public function cerrar(): void
    {
        $this->puerto->cerrar();
    }

    /** Trabajo periodico: abrir/reabrir el puerto, reenviar CFG, PING y vigilar el silencio. */
    public function tick(float $ahora): void
    {
        if (!$this->puerto->abierto()) {
            if ($ahora >= $this->reintento) {
                $this->abrir($ahora);
            }
            return;
        }
        try {
            if (in_array($this->estado, ['configurando', 'error_config'], true) && $ahora - $this->ultimoCfg >= 2.0) {
                $this->enviar('CFG', (string) ++$this->seq, (string) $this->periodoMs);
                $this->ultimoCfg = $ahora;
            }
            if ($this->estado === 'en_linea' || $this->estado === 'sin_respuesta') {
                if ($ahora - $this->ultimoPing >= $this->intervaloPing) {
                    $this->pings[++$this->seq] = $ahora;
                    $this->pings = array_slice($this->pings, -10, null, true);
                    $this->enviar('PING', (string) $this->seq);
                    $this->ultimoPing = $ahora;
                }
                // el plazo se cuenta desde la ultima MEDICION: una estacion que contesta PING
                // pero ya no mide (sensor averiado) tambien queda marcada
                $limite = max(3 * $this->periodoMs / 1000, 2.5);
                if ($this->estado === 'en_linea' && $ahora - $this->ultimaMedicion > $limite) {
                    $this->cambiarEstado('sin_respuesta', sprintf('sin mediciones desde hace %.1f s', $ahora - $this->ultimaMedicion));
                }
            }
        } catch (RuntimeException $e) {
            $this->perder($ahora, $e->getMessage());
        }
    }

    /**
     * El puerto tiene bytes: leer las lineas completas y procesarlas.
     * @return list<Lectura>
     */
    public function alLeer(float $ahora): array
    {
        try {
            $lineas = $this->puerto->leerLineas();
        } catch (RuntimeException $e) {
            $this->perder($ahora, $e->getMessage());
            return [];
        }
        $lecturas = [];
        foreach ($lineas as $linea) {
            $campos = Protocolo::analizar($linea);
            if ($campos === null) {
                $this->errores++;
                $this->erroresCrc++;
                continue;                                    // trama danada: se descarta completa
            }
            array_push($lecturas, ...$this->atender($campos, $ahora));
        }
        return $lecturas;
    }

    /** @param list<string> $campos @return list<Lectura> */
    private function atender(array $campos, float $ahora): array
    {
        $tipo = $campos[0];
        switch ($tipo) {
            case 'OK':
                $this->tramasOk++;
                $this->ultimaVez = $ahora;
                $this->cambiarEstado('en_linea', sprintf('%s · %s', $this->puerto->formato(), $campos[3] ?? ''));
                $this->ultimoPing = $ahora;
                $this->ultimaMedicion = $ahora;      // plazo para la primera medicion
                return [];
            case 'PONG':
                $this->tramasOk++;
                $this->ultimaVez = $ahora;
                $seq = (int) ($campos[1] ?? 0);
                if (isset($this->pings[$seq])) {
                    $this->rttMs = round(($ahora - $this->pings[$seq]) * 1000, 1);
                    unset($this->pings[$seq]);
                }
                return [];
            case 'ERR':
                $this->errores++;
                if (($campos[2] ?? '') === 'CFG') {
                    $this->cambiarEstado('error_config', "la estacion rechazo el formato {$this->puerto->formato()}");
                }
                return [];
            case 'MED':
                return $this->medicion($campos, $ahora);
            default:
                $this->errores++;
                return [];
        }
    }

    /** $MED,n,pm25=18.4,pm10=31.0 -> lecturas; valores fuera de rango se descartan. */
    private function medicion(array $campos, float $ahora): array
    {
        $this->tramasOk++;
        $this->ultimaVez = $ahora;
        $this->ultimaMedicion = $ahora;
        if ($this->estado !== 'en_linea') {
            $this->cambiarEstado('en_linea', $this->puerto->formato());
        }
        $lecturas = [];
        foreach (array_slice($campos, 2) as $par) {
            [$var, $valor] = array_pad(explode('=', $par, 2), 2, '');
            if (!is_numeric($valor) || !Variables::valido($var, (float) $valor)) {
                $this->errores++;
                continue;
            }
            $lecturas[] = new Lectura($this->id, $var, (float) $valor, $ahora);
        }
        $this->lecturas += count($lecturas);
        return $lecturas;
    }

    public function resumen(): array
    {
        return parent::resumen() + [
            'formato' => $this->puerto->formato(), 'ruta' => $this->puerto->ruta,
            'rtt_ms' => $this->rttMs, 'errores_crc' => $this->erroresCrc, 'reconexiones' => $this->reconexiones,
        ];
    }
}
