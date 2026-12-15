<?php

namespace App\Filament\Pages\Informes;

use App\Application\Printing\PrintSalesReport;
use App\Application\Printing\QueueTicketResult;
use App\Contracts\EstablishmentContextInterface;
use App\Services\ReportesService;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class VentasReport extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Informes';

    protected static ?int $navigationSort = 10;

    protected static ?string $slug = 'informes/ventas';

    protected static ?string $title = 'Informe de Ventas';

    protected string $view = 'filament.admin.pages.informes.ventas-report';

    public string $fechaInicio = '';

    public string $fechaFin = '';

    public ?int $establecimientoId = null;

    public string $periodoActivo = 'mes';

    public array $resumen = [
        'ventas_brutas' => 0,
        'total_descuentos' => 0,
        'total_ventas' => 0,
        'cantidad_pedidos' => 0,
        'ticket_promedio' => 0,
    ];

    public array $financiero = [
        'ventas_brutas' => 0,
        'total_descuentos' => 0,
        'ventas_netas' => 0,
        'ventas_efectivo' => 0,
        'ventas_tarjeta' => 0,
        'cantidad_pedidos' => 0,
        'ticket_promedio' => 0,
        'pedidos_anulados' => 0,
        'sesiones_cerradas' => 0,
        'total_fondo_inicial' => 0,
        'total_gastos' => 0,
        'total_efectivo_esperado' => 0,
        'total_efectivo_contado' => 0,
        'total_diferencia' => 0,
        'efectivo_neto_periodo' => 0,
        'efectivo_mas_caja' => 0,
        'gastos' => [],
    ];

    public array $metodosPago = [];

    public array $topProductos = [];

    public array $ventasSucursal = [];

    public bool $showSucursalFilter = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('ver_reportes') ?? false;
    }

    public function mount(): void
    {
        $this->aplicarPeriodo('mes');
        $this->showSucursalFilter = app(EstablishmentContextInterface::class)->accessible()->count() > 1;
    }

    public function aplicarPeriodo(string $preset): void
    {
        $hoy = now();

        [$inicio, $fin] = match ($preset) {
            'hoy' => [$hoy->copy(), $hoy->copy()],
            '7d' => [$hoy->copy()->subDays(6), $hoy->copy()],
            'mes_anterior' => [$hoy->copy()->subMonthNoOverflow()->startOfMonth(), $hoy->copy()->subMonthNoOverflow()->endOfMonth()],
            default => [$hoy->copy()->startOfMonth(), $hoy->copy()],
        };

        $this->periodoActivo = in_array($preset, ['hoy', '7d', 'mes', 'mes_anterior'], true) ? $preset : 'mes';
        $this->fechaInicio = $inicio->format('Y-m-d');
        $this->fechaFin = $fin->format('Y-m-d');

        $this->submitForm();
    }

    public function submitForm(): void
    {
        $desde = Carbon::parse($this->fechaInicio)->startOfDay();
        $hasta = Carbon::parse($this->fechaFin)->endOfDay();

        $service = app(ReportesService::class);

        $this->resumen = $service->ventasResumen($desde, $hasta, $this->establecimientoId);
        $this->financiero = $service->resumenFinanciero($desde, $hasta, $this->establecimientoId);
        $this->metodosPago = $service->ventasPorMetodoPago($desde, $hasta, $this->establecimientoId)->toArray();
        $this->topProductos = $service->topProductos($desde, $hasta, $this->establecimientoId)->toArray();
        $this->ventasSucursal = $service->ventasPorSucursal($desde, $hasta, $this->establecimientoId)->toArray();
    }

    public function imprimirComprobanteTermico(): void
    {
        $user = auth()->user();

        if ($user === null || ! $user->can('ver_reportes')) {
            abort(403);
        }

        $desde = Carbon::parse($this->fechaInicio)->startOfDay();
        $hasta = Carbon::parse($this->fechaFin)->endOfDay();

        $result = app(PrintSalesReport::class)->handle($desde, $hasta, $this->establecimientoId, $user);

        if ($result->status === QueueTicketResult::NO_PRINTER) {
            Notification::make()
                ->warning()
                ->title('Sin impresora de tickets activa')
                ->body('No se encontró una impresora de tickets activa para imprimir el comprobante de ventas.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Comprobante térmico enviado a impresión')
            ->body('Trabajo #'.$result->trabajo?->getKey().' encolado correctamente.')
            ->send();
    }

    public function getPdfUrlProperty(): string
    {
        return route('informes.ventas.comprobante-pdf', array_filter([
            'fecha_inicio' => $this->fechaInicio,
            'fecha_fin' => $this->fechaFin,
            'establecimiento_id' => $this->establecimientoId,
        ], fn ($value): bool => $value !== null && $value !== ''));
    }
}
