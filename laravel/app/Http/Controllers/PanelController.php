<?php
/**
 * PanelController - Dashboard (vista con Vue.js) y API JSON que lo alimenta.
 *
 *   GET /                      dashboard
 *   GET /api/estado            dispositivos, ultimo valor por variable, alertas activas
 *   GET /api/serie/{variable}  ?segundos=300  puntos por dispositivo
 *   GET /api/alertas           ?limite=20     historial de alertas
 */
namespace App\Http\Controllers;

use App\EcoMonitor\Panel;
use App\EcoMonitor\Variables;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PanelController extends Controller
{
    private function panel(): Panel
    {
        return new Panel(DB::connection()->getPdo());
    }

    public function index()
    {
        return view('dashboard', ['umbrales' => config('ecomonitor.umbrales', [])]);
    }

    public function estado(): JsonResponse
    {
        return response()->json($this->panel()->estado(microtime(true)));
    }

    public function serie(Request $request, string $variable): JsonResponse
    {
        if (!Variables::existe($variable)) {
            return response()->json(['error' => "variable desconocida: $variable"], 404);
        }
        $segundos = (int) $request->query('segundos', 300);
        return response()->json($this->panel()->serie($variable, $segundos, microtime(true)));
    }

    public function alertas(Request $request): JsonResponse
    {
        return response()->json($this->panel()->alertas((int) $request->query('limite', 20)));
    }
}
