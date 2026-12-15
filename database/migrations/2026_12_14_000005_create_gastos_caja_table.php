<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sesion_cajas', function (Blueprint $table): void {
            $table->decimal('total_gastos', 10, 2)->default(0)->after('total_ventas');
        });

        Schema::create('gastos_caja', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sesion_caja_id')->constrained('sesion_cajas')->cascadeOnDelete();
            $table->foreignId('establecimiento_id')->constrained('establecimientos')->cascadeOnDelete();
            $table->foreignId('usuario_id')->constrained('usuarios')->restrictOnDelete();
            $table->string('concepto', 150);
            $table->decimal('monto', 10, 2);
            $table->string('observacion', 250)->nullable();
            $table->timestamps();

            $table->index(['establecimiento_id', 'created_at'], 'gastos_caja_est_fecha_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gastos_caja');

        Schema::table('sesion_cajas', function (Blueprint $table): void {
            $table->dropColumn('total_gastos');
        });
    }
};
