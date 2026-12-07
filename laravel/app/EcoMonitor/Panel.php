<?php
/**
 * Panel.php - Consultas que alimentan el dashboard (las usa el PanelController de Laravel).
 */
namespace App\EcoMonitor;

use PDO;

final class Panel
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Estado general: dispositivos, ultimo valor de cada variable y alertas activas. */
    public function estado(float $ahora): array
    {
        $disp = [];
        foreach ($this->pdo->query('SELECT * FROM eco_dispositivos ORDER BY tipo DESC, id') as $d) {
            $extra = json_decode((string) $d['datos'], true) ?: [];
            $ultima = $d['ultima_vez'] !== null ? (float) $d['ultima_vez'] : null;
            // si el recolector dejo de publicar, nada esta "en linea" aunque la tabla lo diga
            $publicado = $ahora - (float) $d['actualizado'];
            $estado = $publicado > 10 ? 'recolector_detenido' : $d['estado'];
            $disp[] = [
                'id' => $d['id'], 'descripcion' => $d['descripcion'], 'tipo' => $d['tipo'], 'origen' => $d['origen'],
                'estado' => $estado, 'detalle' => $d['detalle'],
                'hace_s' => $ultima !== null ? round($ahora - $ultima, 1) : null,
                'tramas_ok' => (int) $d['tramas_ok'], 'errores' => (int) $d['errores'], 'lecturas' => (int) $d['lecturas'],
                'formato' => $extra['formato'] ?? null, 'rtt_ms' => $extra['rtt_ms'] ?? null,
                'latencia_ms' => $extra['latencia_ms'] ?? null, 'errores_crc' => $extra['errores_crc'] ?? null,
            ];
        }

        $variables = [];
        foreach (Variables::CATALOGO as $clave => [$nombre, $unidad]) {
            $variables[$clave] = ['clave' => $clave, 'nombre' => $nombre, 'unidad' => $unidad, 'fuentes' => []];
        }
        $sql = 'SELECT l.dispositivo, l.variable, l.valor, l.ts FROM eco_lecturas l
                JOIN (SELECT dispositivo, variable, MAX(id) AS id FROM eco_lecturas GROUP BY dispositivo, variable) u
                ON l.id = u.id ORDER BY l.dispositivo';
        foreach ($this->pdo->query($sql) as $r) {
            if (!isset($variables[$r['variable']])) {
                continue;
            }
            $variables[$r['variable']]['fuentes'][] = [
                'dispositivo' => $r['dispositivo'], 'valor' => round((float) $r['valor'], 2),
                'hace_s' => round($ahora - (float) $r['ts'], 1),
            ];
        }

        $alertas = $this->pdo->query('SELECT * FROM eco_alertas WHERE fin IS NULL ORDER BY inicio DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM eco_lecturas WHERE ts >= ?');
        $st->execute([$ahora - 60]);

        return [
            'generado' => $ahora,
            'dispositivos' => $disp,
            'variables' => array_values($variables),
            'alertas_activas' => array_map([$this, 'alerta'], $alertas),
            'lecturas_ultimo_minuto' => (int) $st->fetchColumn(),
        ];
    }

    /** Serie de una variable en los ultimos $segundos, una lista de puntos por dispositivo. */
    public function serie(string $variable, int $segundos, float $ahora): array
    {
        if (!Variables::existe($variable)) {
            throw new \InvalidArgumentException("variable desconocida: $variable");
        }
        $segundos = max(30, min($segundos, 86400));
        $st = $this->pdo->prepare('SELECT dispositivo, valor, ts FROM eco_lecturas
            WHERE variable = ? AND ts >= ? ORDER BY ts');
        $st->execute([$variable, $ahora - $segundos]);
        $series = [];
        foreach ($st as $r) {
            $series[$r['dispositivo']][] = [round((float) $r['ts'], 2), round((float) $r['valor'], 2)];
        }
        // como maximo 300 puntos por serie: promedio por intervalos iguales de tiempo
        foreach ($series as &$puntos) {
            $puntos = self::reducir($puntos, 300);
        }
        unset($puntos);
        return [
            'variable' => $variable, 'nombre' => Variables::CATALOGO[$variable][0],
            'unidad' => Variables::unidad($variable), 'desde' => $ahora - $segundos, 'hasta' => $ahora,
            'series' => $series,
        ];
    }

    public function alertas(int $limite = 20): array
    {
        $st = $this->pdo->prepare('SELECT * FROM eco_alertas ORDER BY inicio DESC LIMIT ?');
        $st->bindValue(1, max(1, min($limite, 200)), PDO::PARAM_INT);
        $st->execute();
        return array_map([$this, 'alerta'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private function alerta(array $a): array
    {
        return [
            'id' => (int) $a['id'], 'dispositivo' => $a['dispositivo'], 'variable' => $a['variable'],
            'unidad' => Variables::unidad($a['variable']), 'nivel' => $a['nivel'],
            'valor' => (float) $a['valor'], 'maximo' => (float) $a['maximo'], 'umbral' => (float) $a['umbral'],
            'inicio' => (float) $a['inicio'], 'fin' => $a['fin'] !== null ? (float) $a['fin'] : null,
        ];
    }

    /** @param list<array{0: float, 1: float}> $p */
    private static function reducir(array $p, int $max): array
    {
        $n = count($p);
        if ($n <= $max) {
            return $p;
        }
        $t0 = $p[0][0];
        $paso = ($p[$n - 1][0] - $t0) / $max;
        $cubetas = [];
        foreach ($p as [$t, $v]) {
            $i = min($max - 1, (int) (($t - $t0) / $paso));
            $cubetas[$i][] = [$t, $v];
        }
        $salida = [];
        foreach ($cubetas as $c) {
            $salida[] = [round(array_sum(array_column($c, 0)) / count($c), 2), round(array_sum(array_column($c, 1)) / count($c), 2)];
        }
        return $salida;
    }
}
