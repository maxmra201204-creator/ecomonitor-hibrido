<?php
/** Lectura.php - Una medicion normalizada: que dispositivo, que variable, cuanto y cuando. */
namespace App\EcoMonitor;

final class Lectura
{
    public function __construct(
        public readonly string $dispositivo,
        public readonly string $variable,
        public readonly float $valor,
        public readonly float $ts,
    ) {
    }
}
