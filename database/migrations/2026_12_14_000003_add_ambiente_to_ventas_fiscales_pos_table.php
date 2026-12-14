<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas_fiscales_pos', function (Blueprint $table): void {
            $table->string('ambiente', 2)->nullable()->after('metodo_pago');
        });
    }

    public function down(): void
    {
        Schema::table('ventas_fiscales_pos', function (Blueprint $table): void {
            $table->dropColumn('ambiente');
        });
    }
};
