<?php

use App\Http\Controllers\PanelController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PanelController::class, 'index']);

Route::prefix('api')->group(function () {
    Route::get('/estado', [PanelController::class, 'estado']);
    Route::get('/serie/{variable}', [PanelController::class, 'serie']);
    Route::get('/alertas', [PanelController::class, 'alertas']);
});
