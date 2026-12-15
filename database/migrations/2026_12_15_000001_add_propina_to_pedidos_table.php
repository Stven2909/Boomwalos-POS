<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->boolean('propina_activa')->default(false)->after('descuento_aplicado_por_id');
            $table->decimal('propina_porcentaje', 5, 2)->default(0)->after('propina_activa');
            $table->decimal('propina_monto', 10, 2)->default(0)->after('propina_porcentaje');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropColumn([
                'propina_activa',
                'propina_porcentaje',
                'propina_monto',
            ]);
        });
    }
};
