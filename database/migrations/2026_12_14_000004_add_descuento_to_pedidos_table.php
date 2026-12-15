<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->string('descuento_tipo', 20)->nullable()->after('estado_comercial');
            $table->decimal('descuento_valor', 10, 2)->default(0)->after('descuento_tipo');
            $table->decimal('descuento_monto', 10, 2)->default(0)->after('descuento_valor');
            $table->string('descuento_motivo', 150)->nullable()->after('descuento_monto');
            $table->foreignId('descuento_aplicado_por_id')
                ->nullable()
                ->after('descuento_motivo')
                ->constrained('usuarios')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('descuento_aplicado_por_id');
            $table->dropColumn([
                'descuento_tipo',
                'descuento_valor',
                'descuento_monto',
                'descuento_motivo',
            ]);
        });
    }
};
