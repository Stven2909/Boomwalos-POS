<?php

namespace App\Application\Printing;

use App\Contracts\AuditLoggerInterface;
use App\Enums\EstadoImpresion;
use App\Enums\EstadoLineaPedido;
use App\Enums\TipoImpresora;
use App\Enums\TipoTrabajoImpresion;
use App\Jobs\ProcessPrintJob;
use App\Models\Impresora;
use App\Models\Pedido;
use App\Models\TrabajoImpresion;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Encola la impresión de una Pre-cuenta 80mm antes del cobro.
 * No cobra el pedido, no cierra la mesa y no emite DTE a Hacienda.
 */
class QueuePreCuentaTicket
{
    public function __construct(
        private readonly RenderPreCuentaTicket $renderer,
        private readonly AuditLoggerInterface $auditLogger,
    ) {}

    public function handle(Pedido $pedido, User $actor): QueueTicketResult
    {
        if (! $pedido->isUnpaid()) {
            throw ValidationException::withMessages([
                'pedido' => 'La pre-cuenta solo se emite antes de cobrar el pedido.',
            ]);
        }

        $tieneActivos = $pedido->detalles()
            ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
            ->exists();

        if (! $tieneActivos) {
            throw ValidationException::withMessages([
                'pedido' => 'Agrega al menos un producto antes de imprimir la pre-cuenta.',
            ]);
        }

        $printer = Impresora::buscar(TipoImpresora::TICKET, $pedido->establecimiento_id);

        if (! $printer) {
            return QueueTicketResult::noPrinter();
        }

        $trabajo = TrabajoImpresion::create([
            'original_uid' => 'precuenta-'.$pedido->getKey().'-'.Str::uuid(),
            'impresora_id' => $printer->getKey(),
            'pedido_id' => $pedido->getKey(),
            'tipo_trabajo' => TipoTrabajoImpresion::PRE_CUENTA,
            'es_reimpresion' => false,
            'estado' => EstadoImpresion::PENDIENTE,
            'contenido' => $this->renderer->render($pedido, $actor),
        ]);

        $this->auditLogger->record($pedido, $actor, 'precuenta_impresa', [
            'trabajo_impresion_id' => $trabajo->getKey(),
            'total_estimado' => $pedido->total(),
        ]);

        ProcessPrintJob::dispatch($trabajo->getKey())->afterCommit();

        return QueueTicketResult::created($trabajo);
    }
}
