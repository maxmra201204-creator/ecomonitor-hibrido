<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eco_dispositivos', function (Blueprint $t) {
            $t->string('id', 40)->primary();
            $t->string('descripcion', 120);
            $t->string('tipo', 10);                 // serial | api
            $t->string('origen', 10);               // local | externa
            $t->string('estado', 20);
            $t->string('detalle', 200)->default('');
            $t->double('ultima_vez')->nullable();   // segundos Unix
            $t->unsignedInteger('tramas_ok')->default(0);
            $t->unsignedInteger('errores')->default(0);
            $t->unsignedInteger('lecturas')->default(0);
            $t->text('datos')->nullable();          // resumen completo en JSON
            $t->double('actualizado');
        });

        Schema::create('eco_lecturas', function (Blueprint $t) {
            $t->id();
            $t->string('dispositivo', 40);
            $t->string('variable', 10);
            $t->double('valor');
            $t->double('ts');
            $t->index(['variable', 'ts']);
            $t->index(['dispositivo', 'variable', 'id']);
        });

        Schema::create('eco_alertas', function (Blueprint $t) {
            $t->id();
            $t->string('dispositivo', 40);
            $t->string('variable', 10);
            $t->string('nivel', 10);                // aviso | critico
            $t->double('valor');
            $t->double('umbral');
            $t->double('inicio');
            $t->double('fin')->nullable();          // null = activa
            $t->double('maximo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eco_alertas');
        Schema::dropIfExists('eco_lecturas');
        Schema::dropIfExists('eco_dispositivos');
    }
};
