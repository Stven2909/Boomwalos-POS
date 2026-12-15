<?php

namespace App\Application\Printing;

use App\Enums\EstadoImpresion;
use App\Enums\TipoImpresora;
use App\Enums\TipoTrabajoImpresion;
use App\Jobs\ProcessPrintJob;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\Impresora;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\ReportesService;
use Carbon\Carbon;
use Illuminate\Support\Str;

class PrintSalesReport
{
    public function __construct(
        private readonly ReportesService $reportesService,
        private readonly RenderSalesReportTicket $renderer,
    ) {}

    public function handle(Carbon $desde, Carbon $hasta, ?int $establecimientoId, User $actor): QueueTicketResult
    {
        $resolvedEstId = $establecimientoId ?? $actor->establecimiento_id;
        $printer = Impresora::buscar(TipoImpresora::TICKET, $resolvedEstId);

        if (! $printer) {
            return QueueTicketResult::noPrinter();
        }

        $financiero = $this->reportesService->resumenFinanciero($desde, $hasta, $establecimientoId);
        $topProductos = $this->reportesService->topProductos($desde, $hasta, $establecimientoId, 5)->toArray();

        $establecimiento = $establecimientoId !== null
            ? Establecimiento::query()->find($establecimientoId)
            : null;

        $configFiscal = ConfiguracionFiscal::query()
            ->when($resolvedEstId !== null, fn ($q) => $q->where('establecimiento_id', $resolvedEstId))
            ->first()
            ?? ConfiguracionFiscal::query()->first();

        $contenido = $this->renderer->render(
            $desde,
            $hasta,
            $financiero,
            $topProductos,
            $establecimiento,
            $configFiscal,
            $actor,
        );

        $trabajo = TrabajoImpresion::create([
            'original_uid' => 'sales-report-'.Str::uuid(),
            'impresora_id' => $printer->getKey(),
            'pedido_id' => null,
            'tanda_id' => null,
            'tipo_trabajo' => TipoTrabajoImpresion::CORTE_CAJA,
            'es_reimpresion' => false,
            'estado' => EstadoImpresion::PENDIENTE,
            'contenido' => $contenido,
        ]);

        ProcessPrintJob::dispatch($trabajo->getKey())->afterCommit();

        return QueueTicketResult::created($trabajo);
    }
}
