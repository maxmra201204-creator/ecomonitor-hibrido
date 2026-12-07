<?php
/**
 * Dispositivo.php - Lo comun a cualquier fuente de datos: identidad, estado y contadores.
 *
 * Estados: iniciando, configurando, en_linea, sin_respuesta, error_config, error, desconectado
 */
namespace App\EcoMonitor;

abstract class Dispositivo
{
    public string $estado = 'iniciando';
    public string $detalle = '';
    public ?float $ultimaVez = null;         // ultima trama o respuesta valida
    public int $tramasOk = 0;
    public int $errores = 0;
    public int $lecturas = 0;
    /** @var callable|null */
    public $bitacora = null;

    public function __construct(
        public readonly string $id,
        public readonly string $descripcion,
        public readonly string $tipo,         // serial | api
        public readonly string $origen,       // local (estacion propia) | externa (API de terceros)
    ) {
    }

    protected function cambiarEstado(string $nuevo, string $detalle = ''): void
    {
        if ($nuevo !== $this->estado || $detalle !== $this->detalle) {
            $this->registrar("estado {$this->estado} -> $nuevo" . ($detalle !== '' ? " ($detalle)" : ''));
            $this->estado = $nuevo;
            $this->detalle = $detalle;
        }
    }

    protected function registrar(string $mensaje): void
    {
        if ($this->bitacora) {
            ($this->bitacora)($this->id, $mensaje);
        }
    }

    /** @return array<string, mixed> */
    public function resumen(): array
    {
        return [
            'id' => $this->id, 'descripcion' => $this->descripcion, 'tipo' => $this->tipo,
            'origen' => $this->origen, 'estado' => $this->estado, 'detalle' => $this->detalle,
            'ultima_vez' => $this->ultimaVez, 'tramas_ok' => $this->tramasOk,
            'errores' => $this->errores, 'lecturas' => $this->lecturas,
        ];
    }
}
