<?php

namespace App\Application\Printing;

use App\Enums\EstadoImpresion;
use App\Enums\EstadoVentaFiscal;
use App\Enums\TipoImpresora;
use App\Enums\TipoTrabajoImpresion;
use App\Jobs\ProcessPrintJob;
use App\Models\Impresora;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\VentaFiscalPos;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Encola la reimpresión manual de la Representación Gráfica de un DTE ya sellado
 * por Hacienda (para clientes que solicitan copia física en el local).
 */
class ReprintDte
{
    public function __construct(
        private readonly RenderDteTicket $renderer,
    ) {}

    public function handle(VentaFiscalPos $venta, User $actor, ?string $motivo = null): QueueTicketResult
    {
        if (
            $venta->estado !== EstadoVentaFiscal::SINCRONIZADO
            || blank($venta->codigo_generacion)
            || blank($venta->sello_recepcion)
        ) {
            throw ValidationException::withMessages([
                'venta' => 'Solo se puede reimprimir la Representación Gráfica de un DTE ya sellado por Hacienda.',
            ]);
        }

        $printer = Impresora::buscar(TipoImpresora::TICKET, $venta->establecimiento_id);

        if (! $printer) {
            return QueueTicketResult::noPrinter();
        }

        $trabajo = TrabajoImpresion::create([
            'original_uid' => 'dte-reprint-'.Str::uuid(),
            'impresora_id' => $printer->getKey(),
            'pedido_id' => $venta->pedido_id,
            'tipo_trabajo' => TipoTrabajoImpresion::TICKET,
            'es_reimpresion' => true,
            'usuario_reimpresion_id' => $actor->getKey(),
            'motivo_reimpresion' => trim((string) $motivo) !== ''
                ? trim((string) $motivo)
                : 'Reimpresión manual de Representación Gráfica DTE',
            'estado' => EstadoImpresion::PENDIENTE,
            'contenido' => $this->renderer->render($venta),
        ]);

        ProcessPrintJob::dispatch($trabajo->getKey())->afterCommit();

        return QueueTicketResult::created($trabajo);
    }
}
