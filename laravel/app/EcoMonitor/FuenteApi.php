<?php
/**
 * FuenteApi.php - Fuente de datos externa por HTTP (API de terceros), sin bloquear.
 *
 * Sigue el formato de Open-Meteo (https://open-meteo.com), que no pide clave:
 *
 *   GET /v1/air-quality?latitude=19.43&longitude=-99.13&current=pm2_5,pm10,nitrogen_dioxide,ozone
 *   -> {"current": {"time": "2026-12-07T15:00", "pm2_5": 21.3, "pm10": 38.0, ...}, ...}
 *
 * Las peticiones van en un curl_multi compartido: el Recolector llama curl_multi_exec()
 * en cada vuelta del ciclo y la respuesta se procesa cuando llega, mientras los puertos
 * seriales siguen atendiendose. Si la API falla, el siguiente intento espera el doble
 * (hasta 60 s) para no saturarla.
 */
namespace App\EcoMonitor;

final class FuenteApi extends Dispositivo
{
    private ?\CurlHandle $peticion = null;
    private float $enviadaEn = 0.0;
    private float $proxima = 0.0;
    private int $fallosSeguidos = 0;
    public ?float $latenciaMs = null;

    /**
     * @param array<string, string> $mapa campo de la API => variable de EcoMonitor
     */
    public function __construct(
        string $id,
        string $descripcion,
        public readonly string $url,
        public readonly array $mapa,
        public readonly float $periodo = 10.0,
        public readonly float $timeout = 5.0,
    ) {
        parent::__construct($id, $descripcion, 'api', 'externa');
    }

    public function peticion(): ?\CurlHandle
    {
        return $this->peticion;
    }

    /** Al detener el recolector: descartar la peticion en curso. */
    public function cancelar(\CurlMultiHandle $multi): void
    {
        if ($this->peticion !== null) {
            curl_multi_remove_handle($multi, $this->peticion);
            curl_close($this->peticion);
            $this->peticion = null;
        }
    }

    public function tick(float $ahora, \CurlMultiHandle $multi): void
    {
        if ($this->peticion === null && $ahora >= $this->proxima) {
            $h = curl_init($this->url);
            curl_setopt_array($h, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
                CURLOPT_CONNECTTIMEOUT_MS => 2000,
                CURLOPT_USERAGENT => 'EcoMonitor/1.0 (CivicFlow Tech)',
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            curl_multi_add_handle($multi, $h);
            $this->peticion = $h;
            $this->enviadaEn = $ahora;
            if ($this->estado === 'iniciando') {
                $this->cambiarEstado('configurando', 'primera consulta');
            }
        }
        $limite = 3 * $this->periodo + $this->timeout;
        if ($this->estado === 'en_linea' && $ahora - (float) $this->ultimaVez > $limite) {
            $this->cambiarEstado('sin_respuesta', sprintf('sin datos desde hace %.0f s', $ahora - $this->ultimaVez));
        }
    }

    /**
     * La peticion termino (bien o mal).
     * @return list<Lectura>
     */
    public function terminada(\CurlMultiHandle $multi, int $codigoCurl, float $ahora): array
    {
        $h = $this->peticion;
        $this->peticion = null;
        $cuerpo = curl_multi_getcontent($h);
        $http = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $error = curl_error($h);
        curl_multi_remove_handle($multi, $h);
        curl_close($h);
        $this->latenciaMs = round(($ahora - $this->enviadaEn) * 1000, 1);

        if ($codigoCurl !== CURLE_OK) {
            return $this->fallo($ahora, $error !== '' ? $error : "curl $codigoCurl");
        }
        if ($http !== 200) {
            return $this->fallo($ahora, "HTTP $http");
        }
        $json = json_decode((string) $cuerpo, true);
        if (!is_array($json) || !is_array($json['current'] ?? null)) {
            return $this->fallo($ahora, 'respuesta sin "current"');
        }
        $lecturas = [];
        foreach ($this->mapa as $campo => $variable) {
            $valor = $json['current'][$campo] ?? null;
            if (is_int($valor) || is_float($valor)) {
                if (Variables::valido($variable, (float) $valor)) {
                    $lecturas[] = new Lectura($this->id, $variable, (float) $valor, $ahora);
                    continue;
                }
            }
            $this->errores++;                                  // campo ausente, null o fuera de rango
        }
        if ($lecturas === []) {
            return $this->fallo($ahora, 'la respuesta no trae ninguna variable valida');
        }
        $this->tramasOk++;
        $this->lecturas += count($lecturas);
        $this->ultimaVez = $ahora;
        $this->fallosSeguidos = 0;
        $this->proxima = $ahora + $this->periodo;
        $this->cambiarEstado('en_linea', 'HTTP 200');
        return $lecturas;
    }

    /** @return list<Lectura> */
    private function fallo(float $ahora, string $motivo): array
    {
        $this->errores++;
        $this->fallosSeguidos++;
        $espera = min($this->periodo * 2 ** ($this->fallosSeguidos - 1), 60.0);
        $this->proxima = $ahora + $espera;
        $this->cambiarEstado('error', sprintf('%s; reintento en %.0f s', $motivo, $espera));
        return [];
    }

    public function resumen(): array
    {
        return parent::resumen() + ['url' => $this->url, 'latencia_ms' => $this->latenciaMs];
    }
}
