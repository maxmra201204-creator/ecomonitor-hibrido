<?php

namespace Tests\Feature;

use App\EcoMonitor\Almacen;
use App\EcoMonitor\DispositivoSerial;
use App\EcoMonitor\Lectura;
use App\EcoMonitor\PuertoSerial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EcoMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function sembrar(): void
    {
        $a = new Almacen(DB::connection()->getPdo());
        $ahora = microtime(true);
        $d = new DispositivoSerial('estacion-aire', 'Estacion de aire', new PuertoSerial('/tmp/ttyAIRE', 9600));
        $a->actualizarDispositivos([$d], $ahora);
        $a->guardarLecturas([
            new Lectura('estacion-aire', 'pm25', 18.0, $ahora - 2),
            new Lectura('estacion-aire', 'pm25', 31.5, $ahora - 1),
            new Lectura('api-aire', 'pm25', 22.0, $ahora - 1),
            new Lectura('estacion-aire', 'co2', 640, $ahora - 1),
        ]);
        $a->abrirAlerta('estacion-aire', 'pm25', 'aviso', 26.0, 25, $ahora - 1);
    }

    public function test_dashboard_carga_la_aplicacion_vue(): void
    {
        $this->get('/')->assertOk()->assertSee('EcoMonitor')->assertSee('id="app"', false)->assertSee('vue', false);
    }

    public function test_estado_trae_dispositivos_variables_y_alertas(): void
    {
        $this->sembrar();
        $r = $this->getJson('/api/estado')->assertOk();
        $r->assertJsonPath('dispositivos.0.id', 'estacion-aire');
        $r->assertJsonPath('dispositivos.0.formato', '9600 8N1');
        $pm25 = collect($r->json('variables'))->firstWhere('clave', 'pm25');
        $this->assertCount(2, $pm25['fuentes']);
        $this->assertEquals(31.5, collect($pm25['fuentes'])->firstWhere('dispositivo', 'estacion-aire')['valor']);
        $r->assertJsonCount(1, 'alertas_activas');
        $r->assertJsonPath('alertas_activas.0.unidad', 'µg/m³');
        $this->assertSame(4, $r->json('lecturas_ultimo_minuto'));
    }

    public function test_serie_por_dispositivo(): void
    {
        $this->sembrar();
        $r = $this->getJson('/api/serie/pm25?segundos=60')->assertOk();
        $this->assertCount(2, $r->json('series.estacion-aire'));
        $this->assertCount(1, $r->json('series.api-aire'));
        $this->getJson('/api/serie/xyz')->assertNotFound();
    }

    public function test_alertas(): void
    {
        $this->sembrar();
        $this->getJson('/api/alertas')->assertOk()->assertJsonPath('0.nivel', 'aviso');
    }

    public function test_comando_registrado(): void
    {
        $this->artisan('list')->expectsOutputToContain('eco:recolectar')->assertSuccessful();
    }
}
