<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contribuyentes_frecuentes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('establecimiento_id')->constrained('establecimientos')->cascadeOnDelete();
            $table->string('nit', 20);
            $table->string('nrc', 20);
            $table->string('nombre', 250);
            $table->string('nombre_comercial', 250)->nullable();
            $table->string('cod_actividad', 10);
            $table->string('desc_actividad', 250);
            $table->string('departamento', 4);
            $table->string('municipio', 4);
            $table->string('distrito', 4);
            $table->string('complemento', 200);
            $table->string('telefono', 30)->nullable();
            $table->string('correo', 100)->nullable();
            $table->timestamps();

            $table->unique(['establecimiento_id', 'nit'], 'contribuyentes_frecuentes_est_nit_unique');
            $table->index(['establecimiento_id', 'nrc'], 'contribuyentes_frecuentes_est_nrc_index');
            $table->index(['establecimiento_id', 'nombre'], 'contribuyentes_frecuentes_est_nombre_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contribuyentes_frecuentes');
    }
};
