<?php

namespace App\Filament\Pages\Pos;

use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\FlujoPos;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use App\Filament\Pages\Cash\CloseSession;
use App\Filament\Pages\Cash\OpenSession;
use App\Models\GastoCaja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Services\CierreCajaService;
use App\Services\ConfiguracionService;
use App\Services\PedidoService;
use App\Services\PoliticaFlujosPos;
use App\ValueObjects\ConfiguracionFlujosPos;
use Illuminate\Validation\ValidationException;

class ServiceSelection extends PosPage
{
    protected static ?string $slug = 'pos/servicio';

    protected static ?string $title = 'Punto de Venta';

    protected string $view = 'filament.admin.pages.pos.service-selection';

    public ?string $feedback = null;

    public bool $expenseModalOpen = false;

    public string $gastoConcepto = '';

    public string $gastoMonto = '';

    public string $gastoObservacion = '';

    public ?string $gastoError = null;

    public function mount(): void
    {
        if ($this->ensureCashSession()) {
            app(PedidoService::class)->discardEmptyDraftsForUser(auth()->user());
        }

        $this->feedback = session('pos_feedback');
    }

    public function startNewOrder(): void
    {
        if (! $this->ensureCashSession()) {
            return;
        }

        try {
            $pedido = app(PedidoService::class)->startOrder(
                TipoPedido::PARA_LLEVAR,
                auth()->user(),
                null,
                $this->requestedOrigen(),
            );

            $this->redirect(OrderEntry::getUrl(['pedido' => $pedido->getKey()]));
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo iniciar el pedido.';
        }
    }

    public function openOrderSearch(): void
    {
        $this->redirect(ListaPedidos::getUrl(['filtro' => 'abiertos']));
    }

    public function openTables(): void
    {
        if (! app(PoliticaFlujosPos::class)->permite(FlujoPos::MESA_POSTPAGO)) {
            $this->feedback = 'El flujo de mesa está deshabilitado para esta sucursal.';

            return;
        }

        $this->redirect(TableSelection::getUrl([
            'tipo' => TipoPedido::MESA->value,
            'entrada' => 'mesas',
        ]));
    }

    public function openPendingList(): void
    {
        $this->redirect(ListaPedidos::getUrl(['filtro' => 'pendientes']));
    }

    public function openCashState(): void
    {
        if ($this->activeCashSession()) {
            $this->redirect(CloseSession::getUrl());

            return;
        }

        $this->redirect(OpenSession::getUrl());
    }

    public function openExpenseModal(): void
    {
        if (! $this->activeCashSession()) {
            $this->feedback = 'Abre la caja primero para poder reportar gastos.';

            return;
        }

        $this->gastoConcepto = '';
        $this->gastoMonto = '';
        $this->gastoObservacion = '';
        $this->gastoError = null;
        $this->expenseModalOpen = true;
    }

    public function closeExpenseModal(): void
    {
        $this->expenseModalOpen = false;
        $this->gastoError = null;
    }

    public function saveShiftExpense(): void
    {
        $session = $this->activeCashSession();
        if (! $session) {
            $this->closeExpenseModal();
            $this->feedback = 'No hay un turno abierto para registrar gastos.';

            return;
        }

        try {
            $gasto = app(CierreCajaService::class)->registrarGastoEnTurno(
                $session,
                $this->gastoConcepto,
                $this->gastoMonto,
                auth()->user(),
                $this->gastoObservacion !== '' ? $this->gastoObservacion : null,
            );

            $this->closeExpenseModal();
            $this->feedback = 'Gasto reportado: '.$gasto->concepto.' (-'.$this->simboloMoneda.number_format((float) $gasto->monto, 2).'). Se descontará al cierre de caja.';
        } catch (ValidationException $exception) {
            $this->gastoError = collect($exception->errors())->flatten()->first() ?? 'No se pudo registrar el gasto.';
        } catch (\Throwable $exception) {
            $this->gastoError = $exception->getMessage();
        }
    }

    /**
     * @return array<int, array{id: int, concepto: string, monto: float, hora: string, usuario: string}>
     */
    public function getTurnoExpensesProperty(): array
    {
        $session = $this->activeCashSession();
        if (! $session) {
            return [];
        }

        return GastoCaja::query()
            ->where('sesion_caja_id', $session->getKey())
            ->with('usuario')
            ->latest('id')
            ->get()
            ->map(fn (GastoCaja $g): array => [
                'id' => $g->getKey(),
                'concepto' => $g->concepto,
                'monto' => (float) $g->monto,
                'hora' => $g->created_at?->setTimezone('America/El_Salvador')->format('H:i') ?? '',
                'usuario' => $g->usuario?->nombre ?? '',
            ])
            ->all();
    }

    public function getTurnoExpensesTotalProperty(): float
    {
        return round(array_sum(array_column($this->turnoExpenses, 'monto')), 2);
    }

    public function getPendingCountProperty(): int
    {
        $establishment = $this->establishmentOrNull();

        if (! $establishment) {
            return 0;
        }

        return (int) Pedido::query()
            ->where('establecimiento_id', $establishment->getKey())
            ->where('estado_comercial', EstadoComercialPedido::PENDIENTE_COBRO->value)
            ->whereHas('detalles', fn ($query) => $query->where('estado_linea', EstadoLineaPedido::ACTIVA->value))
            ->count();
    }

    public function getFlowSettingsProperty(): ConfiguracionFlujosPos
    {
        return app(PoliticaFlujosPos::class)->actual();
    }

    public function getOpenCountProperty(): int
    {
        $establishment = $this->establishmentOrNull();

        if (! $establishment) {
            return 0;
        }

        return (int) Pedido::query()
            ->where('establecimiento_id', $establishment->getKey())
            ->where('estado_comercial', EstadoComercialPedido::ABIERTO->value)
            ->whereHas('detalles', fn ($query) => $query->where('estado_linea', EstadoLineaPedido::ACTIVA->value))
            ->count();
    }

    public function getCashStateProperty(): ?array
    {
        $session = $this->activeCashSession();

        if (! $session) {
            return null;
        }

        return [
            'cajero' => $session->usuarioApertura?->getFilamentName() ?? 'Cajero',
            'monto_inicial' => (float) $session->monto_inicial,
            'fecha_apertura' => $session->fecha_apertura,
        ];
    }

    public function getTurnoSalesProperty(): ?string
    {
        $session = $this->activeCashSession();

        return $session
            ? $this->netoSales(Pago::query()->where('sesion_caja_id', $session->getKey()))
            : null;
    }

    public function getDaySalesProperty(): string
    {
        $establishment = $this->establishmentOrNull();

        if (! $establishment) {
            return '0.00';
        }

        return $this->netoSales(
            Pago::query()
                ->whereHas('sesionCaja', fn ($query) => $query->where('establecimiento_id', $establishment->getKey()))
                ->whereDate('created_at', now()->toDateString()),
        );
    }

    public function getCashAlertsProperty(): array
    {
        $session = $this->activeCashSession();

        if (! $session) {
            return [[
                'tipo' => 'error',
                'titulo' => 'No hay turno abierto',
                'mensaje' => 'Abre la caja para comenzar a registrar ventas.',
            ]];
        }

        if ($session->fecha_apertura?->startOfDay()->lt(now()->startOfDay())) {
            return [[
                'tipo' => 'warning',
                'titulo' => 'Turno sin cerrar',
                'mensaje' => 'El turno abierto es de un día anterior. Ciérralo para operar con una caja limpia.',
            ]];
        }

        return [];
    }

    public function getSimboloMonedaProperty(): string
    {
        if ($this->establishmentOrNull() === null) {
            return '$';
        }

        return (string) app(ConfiguracionService::class)->get('moneda.simbolo', '$');
    }

    private function netoSales($query): string
    {
        $row = $query->selectRaw(
            'COALESCE(SUM(monto_recibido), 0) as monto, COALESCE(SUM(cambio_devuelto), 0) as cambio',
        )->first();

        return bcsub((string) $row->monto, (string) $row->cambio, 2);
    }

    private function requestedOrigen(): OrigenPedido
    {
        return request()->query('origen') === 'dispositivo'
            ? OrigenPedido::DISPOSITIVO
            : OrigenPedido::CAJA;
    }
}
