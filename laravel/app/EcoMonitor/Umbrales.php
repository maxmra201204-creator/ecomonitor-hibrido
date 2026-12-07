<?php
/**
 * Umbrales.php - Genera alertas cuando una variable rebasa su umbral.
 *
 * Se evalua el promedio movil de las ultimas N lecturas de cada (dispositivo, variable),
 * no la lectura suelta: un pico aislado por ruido no dispara una alerta. Para cerrarla,
 * el promedio debe bajar al 90 % del umbral de aviso (histeresis), asi la alerta no se
 * abre y cierra una y otra vez cuando el valor oscila alrededor del limite.
 */
namespace App\EcoMonitor;

final class Umbrales
{
    /** @var array<string, list<float>> clave dispositivo|variable => ventana de valores */
    private array $ventanas = [];
    /** @var array<string, array{id:int, nivel:string, maximo:float}> alertas abiertas */
    private array $abiertas = [];

    /**
     * @param array<string, array{aviso: float, critico: float}> $limites
     */
    public function __construct(
        private readonly array $limites,
        private readonly int $ventana = 5,
        private readonly float $histeresis = 0.9,
    ) {
    }

    /**
     * @param list<Lectura> $lecturas
     * @return list<string> descripcion de los cambios (para la bitacora)
     */
    public function evaluar(array $lecturas, Almacen $almacen): array
    {
        $cambios = [];
        foreach ($lecturas as $l) {
            $lim = $this->limites[$l->variable] ?? null;
            if ($lim === null) {
                continue;
            }
            $k = "{$l->dispositivo}|{$l->variable}";
            $v = &$this->ventanas[$k];
            $v[] = $l->valor;
            if (count($v) > $this->ventana) {
                array_shift($v);
            }
            $prom = array_sum($v) / count($v);
            unset($v);
            $nivel = $prom >= $lim['critico'] ? 'critico' : ($prom >= $lim['aviso'] ? 'aviso' : null);
            $abierta = $this->abiertas[$k] ?? null;

            if ($abierta === null && $nivel !== null) {
                $umbral = $lim[$nivel];
                $id = $almacen->abrirAlerta($l->dispositivo, $l->variable, $nivel, round($prom, 2), $umbral, $l->ts);
                $this->abiertas[$k] = ['id' => $id, 'nivel' => $nivel, 'maximo' => $prom];
                $cambios[] = sprintf('ALERTA %s %s %s: promedio %.1f >= %.1f %s', strtoupper($nivel),
                    $l->dispositivo, $l->variable, $prom, $umbral, Variables::unidad($l->variable));
            } elseif ($abierta !== null) {
                if ($prom < $lim['aviso'] * $this->histeresis) {
                    $almacen->cerrarAlerta($abierta['id'], $l->ts);
                    unset($this->abiertas[$k]);
                    $cambios[] = sprintf('alerta cerrada %s %s: promedio %.1f', $l->dispositivo, $l->variable, $prom);
                } else {
                    $nuevo = $nivel === 'critico' || $abierta['nivel'] === 'critico' ? 'critico' : 'aviso';
                    if ($nuevo !== $abierta['nivel'] || $prom > $abierta['maximo']) {
                        $max = max($prom, $abierta['maximo']);
                        $almacen->actualizarAlerta($abierta['id'], $nuevo, round($max, 2), $lim[$nuevo]);
                        if ($nuevo !== $abierta['nivel']) {
                            $cambios[] = sprintf('alerta %s %s sube a CRITICO: promedio %.1f', $l->dispositivo, $l->variable, $prom);
                        }
                        $this->abiertas[$k] = ['id' => $abierta['id'], 'nivel' => $nuevo, 'maximo' => $max];
                    }
                }
            }
        }
        return $cambios;
    }

    public function abiertas(): int
    {
        return count($this->abiertas);
    }
}
