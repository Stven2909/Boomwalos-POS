<?php

namespace App\Console\Commands;

use App\Services\PedidoService;
use Illuminate\Console\Command;

class LimpiarBorradoresAbandonados extends Command
{
    protected $signature = 'pos:limpiar-borradores
                            {--horas= : Antigüedad mínima en horas (por defecto config pos.empty_draft_cleanup_hours)}
                            {--establecimiento= : ID de sucursal; si se omite, limpia todas}';

    protected $description = 'Elimina borradores abiertos vacíos y antiguos sin actividad asociada.';

    public function handle(PedidoService $pedidoService): int
    {
        $horasOption = $this->option('horas');
        $horas = $horasOption !== null && $horasOption !== ''
            ? (int) $horasOption
            : (int) config('pos.empty_draft_cleanup_hours', 24);

        if ($horas < 1) {
            $this->error('La antigüedad mínima debe ser de al menos 1 hora.');

            return self::FAILURE;
        }

        $establecimientoOption = $this->option('establecimiento');
        $establecimientoId = null;

        if ($establecimientoOption !== null && $establecimientoOption !== '') {
            if (! is_numeric($establecimientoOption) || (int) $establecimientoOption < 1) {
                $this->error('El ID de sucursal no es válido.');

                return self::FAILURE;
            }

            $establecimientoId = (int) $establecimientoOption;
        }

        $eliminados = $pedidoService->purgeStaleEmptyDrafts($horas, $establecimientoId);

        $this->info("Borradores vacíos antiguos eliminados: {$eliminados}");

        return self::SUCCESS;
    }
}
