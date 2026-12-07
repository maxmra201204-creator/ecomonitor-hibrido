<?php
/**
 * Variables.php - Catalogo de variables que maneja EcoMonitor.
 * Cada fuente (puerto serial o API) se traduce a estas claves y unidades.
 */
namespace App\EcoMonitor;

final class Variables
{
    /** clave => [nombre, unidad, minimo valido, maximo valido] */
    public const CATALOGO = [
        'pm25' => ['PM2.5', 'µg/m³', 0, 1000],
        'pm10' => ['PM10', 'µg/m³', 0, 2000],
        'co2'  => ['CO₂', 'ppm', 250, 10000],
        'temp' => ['Temperatura', '°C', -40, 85],
        'hum'  => ['Humedad', '%', 0, 100],
        'no2'  => ['NO₂', 'µg/m³', 0, 2000],
        'o3'   => ['O₃', 'µg/m³', 0, 2000],
    ];

    public static function existe(string $v): bool
    {
        return isset(self::CATALOGO[$v]);
    }

    /** Un valor fuera del rango fisico del sensor se descarta (lectura danada o sensor averiado). */
    public static function valido(string $v, float $valor): bool
    {
        return self::existe($v) && is_finite($valor)
            && $valor >= self::CATALOGO[$v][2] && $valor <= self::CATALOGO[$v][3];
    }

    public static function unidad(string $v): string
    {
        return self::CATALOGO[$v][1] ?? '';
    }
}
