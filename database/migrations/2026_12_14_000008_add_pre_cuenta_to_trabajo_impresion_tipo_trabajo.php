<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE trabajo_impresion MODIFY COLUMN tipo_trabajo ENUM('TICKET','COMANDA','CORTE_CAJA','PRE_CUENTA') NOT NULL DEFAULT 'COMANDA'");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("UPDATE trabajo_impresion SET tipo_trabajo = 'TICKET' WHERE tipo_trabajo = 'PRE_CUENTA'");
            DB::statement("ALTER TABLE trabajo_impresion MODIFY COLUMN tipo_trabajo ENUM('TICKET','COMANDA','CORTE_CAJA') NOT NULL DEFAULT 'COMANDA'");
        }
    }
};
