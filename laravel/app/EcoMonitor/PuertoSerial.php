<?php
/**
 * PuertoSerial.php - Puerto serial en Linux desde PHP, sin bloquear.
 *
 * Un puerto serial es un archivo de dispositivo (/dev/ttyUSB0, /dev/ttyACM0) que se lee y
 * escribe con fopen/fread/fwrite. Los parametros de la linea (velocidad, bits de datos,
 * paridad, bits de parada) se aplican con `stty`, que llama a tcsetattr() del kernel.
 *
 * El manejador queda en modo no bloqueante: el Recolector lo vigila con stream_select()
 * junto con los demas dispositivos y solo lee cuando el sistema avisa que hay bytes.
 */
namespace App\EcoMonitor;

use RuntimeException;

final class PuertoSerial
{
    private const VELOCIDADES = [1200, 2400, 4800, 9600, 19200, 38400, 57600, 115200];
    private const PARIDADES = ['N' => '-parenb', 'E' => 'parenb -parodd', 'O' => 'parenb parodd'];

    /** @var resource|null */
    private $manejador = null;
    private string $bufer = '';
    public int $bytesEnviados = 0;
    public int $bytesRecibidos = 0;

    public function __construct(
        public readonly string $ruta,
        public readonly int $velocidad = 9600,
        public readonly int $bitsDatos = 8,
        public readonly string $paridad = 'N',
        public readonly int $bitsParada = 1,
    ) {
        if (!in_array($velocidad, self::VELOCIDADES, true)) {
            throw new \InvalidArgumentException("velocidad no soportada: $velocidad");
        }
        if ($bitsDatos < 5 || $bitsDatos > 8 || !isset(self::PARIDADES[$paridad]) || !in_array($bitsParada, [1, 2], true)) {
            throw new \InvalidArgumentException('formato no valido (datos 5-8, paridad N/E/O, parada 1-2)');
        }
    }

    /** Formato corto, por ejemplo "9600 8N1". */
    public function formato(): string
    {
        return "{$this->velocidad} {$this->bitsDatos}{$this->paridad}{$this->bitsParada}";
    }

    public function abierto(): bool
    {
        return $this->manejador !== null;
    }

    /** @return resource */
    public function manejador()
    {
        return $this->manejador;
    }

    public function abrir(): void
    {
        if (!file_exists($this->ruta)) {
            throw new RuntimeException("no existe {$this->ruta}");
        }
        $this->configurar();
        $h = @fopen($this->ruta, 'r+b');
        if ($h === false) {
            throw new RuntimeException("no se pudo abrir {$this->ruta}");
        }
        stream_set_blocking($h, false);
        stream_set_write_buffer($h, 0);
        $this->manejador = $h;
        $this->bufer = '';
    }

    /** raw: sin modo canonico, sin eco y sin traducir \r o \n (los bytes pasan tal cual). */
    private function configurar(): void
    {
        $opciones = sprintf('%d cs%d %s %s raw -echo -echoe -echok -ixon -ixoff -crtscts clocal cread',
            $this->velocidad, $this->bitsDatos, self::PARIDADES[$this->paridad],
            $this->bitsParada === 2 ? 'cstopb' : '-cstopb');
        exec('stty -F ' . escapeshellarg($this->ruta) . " $opciones 2>&1", $salida, $codigo);
        if ($codigo !== 0) {
            throw new RuntimeException('stty fallo: ' . implode(' ', $salida));
        }
        $leida = $this->leerConfiguracion();
        if ($leida !== $this->formato()) {
            throw new RuntimeException("el puerto quedo en $leida y se pidio {$this->formato()}");
        }
    }

    /** Lee la configuracion actual con `stty -a` y la devuelve como "9600 8N1". */
    public function leerConfiguracion(): string
    {
        exec('stty -F ' . escapeshellarg($this->ruta) . ' -a 2>&1', $salida, $codigo);
        $t = implode(' ', $salida);
        if ($codigo !== 0 || !preg_match('/speed (\d+) baud/', $t, $v) || !preg_match('/(?<![-\w])cs([5-8])/', $t, $cs)) {
            throw new RuntimeException("no se pudo leer la configuracion de {$this->ruta}");
        }
        $paridad = preg_match('/(?<![-\w])parenb/', $t) ? (preg_match('/(?<![-\w])parodd/', $t) ? 'O' : 'E') : 'N';
        $parada = preg_match('/(?<![-\w])cstopb/', $t) ? 2 : 1;
        return "{$v[1]} {$cs[1]}{$paridad}{$parada}";
    }

    public function escribir(string $datos): void
    {
        $total = 0;
        $intentos = 0;
        while ($total < strlen($datos)) {
            $n = @fwrite($this->manejador, substr($datos, $total));
            if ($n === false) {
                throw new RuntimeException('error al escribir en el puerto');
            }
            if ($n === 0 && ++$intentos > 100) {
                throw new RuntimeException('el puerto no acepta datos');
            }
            $total += $n;
        }
        $this->bytesEnviados += $total;
    }

    /**
     * Lee lo que haya disponible (sin esperar) y devuelve las lineas completas.
     * Lanza una excepcion si el dispositivo desaparecio (cable desconectado, EIO).
     * @return list<string>
     */
    public function leerLineas(): array
    {
        $datos = @fread($this->manejador, 4096);
        if ($datos === false || ($datos === '' && feof($this->manejador))) {
            throw new RuntimeException('el dispositivo se desconecto');
        }
        $this->bytesRecibidos += strlen($datos);
        $this->bufer .= $datos;
        if (strlen($this->bufer) > 8192) {          // basura sin fin de linea: descartar
            $this->bufer = substr($this->bufer, -1024);
        }
        $lineas = [];
        while (($p = strpos($this->bufer, "\n")) !== false) {
            $lineas[] = substr($this->bufer, 0, $p + 1);
            $this->bufer = substr($this->bufer, $p + 1);
        }
        return $lineas;
    }

    public function cerrar(): void
    {
        if ($this->manejador) {
            @fclose($this->manejador);
            $this->manejador = null;
        }
    }
}
