<?php
/**
 * Almacen.php - Guarda dispositivos, lecturas y alertas con PDO.
 *
 * Laravel le pasa su propia conexion (DB::connection()->getPdo()); las pruebas y el
 * recolector independiente le pasan un PDO de SQLite. Las tablas las crea la migracion
 * de Laravel; crearEsquema() hace lo mismo para SQLite fuera de Laravel.
 */
namespace App\EcoMonitor;

use PDO;

final class Almacen
{
    private \PDOStatement $insertarLectura;

    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            // WAL: el panel puede leer mientras el recolector escribe
            $this->pdo->exec('PRAGMA journal_mode=WAL');
            $this->pdo->exec('PRAGMA busy_timeout=3000');
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function crearEsquema(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS eco_dispositivos (
            id VARCHAR(40) PRIMARY KEY, descripcion VARCHAR(120) NOT NULL, tipo VARCHAR(10) NOT NULL,
            origen VARCHAR(10) NOT NULL, estado VARCHAR(20) NOT NULL, detalle VARCHAR(200) NOT NULL DEFAULT \'\',
            ultima_vez DOUBLE PRECISION NULL, tramas_ok INTEGER NOT NULL DEFAULT 0,
            errores INTEGER NOT NULL DEFAULT 0, lecturas INTEGER NOT NULL DEFAULT 0,
            datos TEXT NULL, actualizado DOUBLE PRECISION NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS eco_lecturas (
            id INTEGER PRIMARY KEY AUTOINCREMENT, dispositivo VARCHAR(40) NOT NULL,
            variable VARCHAR(10) NOT NULL, valor DOUBLE PRECISION NOT NULL, ts DOUBLE PRECISION NOT NULL)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS eco_lecturas_var_ts ON eco_lecturas (variable, ts)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS eco_lecturas_disp_var ON eco_lecturas (dispositivo, variable, id)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS eco_alertas (
            id INTEGER PRIMARY KEY AUTOINCREMENT, dispositivo VARCHAR(40) NOT NULL, variable VARCHAR(10) NOT NULL,
            nivel VARCHAR(10) NOT NULL, valor DOUBLE PRECISION NOT NULL, umbral DOUBLE PRECISION NOT NULL,
            inicio DOUBLE PRECISION NOT NULL, fin DOUBLE PRECISION NULL, maximo DOUBLE PRECISION NOT NULL)');
    }

    /** @param list<Lectura> $lecturas */
    public function guardarLecturas(array $lecturas): void
    {
        if ($lecturas === []) {
            return;
        }
        $this->insertarLectura ??= $this->pdo->prepare(
            'INSERT INTO eco_lecturas (dispositivo, variable, valor, ts) VALUES (?, ?, ?, ?)');
        $this->transaccion(function () use ($lecturas) {
            foreach ($lecturas as $l) {
                $this->insertarLectura->execute([$l->dispositivo, $l->variable, $l->valor, $l->ts]);
            }
        });
    }

    /** @param list<Dispositivo> $dispositivos */
    public function actualizarDispositivos(array $dispositivos, float $ahora): void
    {
        $upd = $this->pdo->prepare('UPDATE eco_dispositivos SET descripcion=?, tipo=?, origen=?, estado=?, detalle=?,
            ultima_vez=?, tramas_ok=?, errores=?, lecturas=?, datos=?, actualizado=? WHERE id=?');
        $ins = $this->pdo->prepare('INSERT INTO eco_dispositivos (descripcion, tipo, origen, estado, detalle,
            ultima_vez, tramas_ok, errores, lecturas, datos, actualizado, id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $this->transaccion(function () use ($dispositivos, $ahora, $upd, $ins) {
        foreach ($dispositivos as $d) {
            $r = $d->resumen();
            $fila = [$r['descripcion'], $r['tipo'], $r['origen'], $r['estado'], mb_substr($r['detalle'], 0, 200),
                $r['ultima_vez'], $r['tramas_ok'], $r['errores'], $r['lecturas'],
                json_encode($r, JSON_UNESCAPED_UNICODE), $ahora, $r['id']];
            $upd->execute($fila);
            if ($upd->rowCount() === 0) {
                $ins->execute($fila);
            }
        }
        });
    }

    /** Un lote en una sola transaccion (si ya hay una abierta, por ejemplo en las pruebas de Laravel, se usa esa). */
    private function transaccion(callable $f): void
    {
        if ($this->pdo->inTransaction()) {
            $f();
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $f();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function abrirAlerta(string $dispositivo, string $variable, string $nivel, float $valor, float $umbral, float $ts): int
    {
        $this->pdo->prepare('INSERT INTO eco_alertas (dispositivo, variable, nivel, valor, umbral, inicio, maximo)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$dispositivo, $variable, $nivel, $valor, $umbral, $ts, $valor]);
        return (int) $this->pdo->lastInsertId();
    }

    public function actualizarAlerta(int $id, string $nivel, float $maximo, float $umbral): void
    {
        $this->pdo->prepare('UPDATE eco_alertas SET nivel=?, umbral=?, maximo=? WHERE id=?')
            ->execute([$nivel, $umbral, $maximo, $id]);
    }

    public function cerrarAlerta(int $id, float $ts): void
    {
        $this->pdo->prepare('UPDATE eco_alertas SET fin=? WHERE id=?')->execute([$ts, $id]);
    }

    /** Conserva solo las lecturas recientes (por omision, 24 h). */
    public function purgar(float $antesDe): int
    {
        $st = $this->pdo->prepare('DELETE FROM eco_lecturas WHERE ts < ?');
        $st->execute([$antesDe]);
        return $st->rowCount();
    }
}
