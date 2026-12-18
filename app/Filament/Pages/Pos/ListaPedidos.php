<?php

namespace App\Filament\Pages\Pos;

use App\Application\Printing\QueueTicketResult;
use App\Application\Printing\ReprintTicket;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\TipoPedido;
use App\Models\Pedido;
use App\Services\PedidoService;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;

class ListaPedidos extends PosPage
{
    use WithPagination;

    protected static ?string $slug = 'pos/pedidos';

    protected static ?string $title = 'Pedidos';

    protected string $view = 'filament.admin.pages.pos.lista-pedidos';

    public string $filtro = 'pendientes';

    public string $search = '';

    public ?string $feedback = null;

    public function mount(): void
    {
        if (! $this->ensureCashSession()) {
            return;
        }

        $this->feedback = session('pos_feedback');
        $filtro = (string) request()->query('filtro', 'pendientes');

        if (in_array($filtro, ['abiertos', 'pendientes', 'todos'], true)) {
            $this->filtro = $filtro;
        }
    }

    public function setFiltro(string $filtro): void
    {
        if (in_array($filtro, ['abiertos', 'pendientes', 'todos'], true)) {
            $this->filtro = $filtro;
            $this->resetPage();
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openOrder(int $pedidoId): void
    {
        $this->openOrRouteOrder($pedidoId);
    }

    public function openComanda(int $pedidoId): void
    {
        $this->openOrRouteOrder($pedidoId);
    }

    private function openOrRouteOrder(int $pedidoId): void
    {
        $establishment = $this->establishmentOrNull();

        if (! $establishment) {
            return;
        }

        $pedido = Pedido::query()
            ->where('establecimiento_id', $establishment->getKey())
            ->find($pedidoId);

        if (! $pedido) {
            $this->feedback = 'La orden ya no está disponible. Puede haber sido descartada o cobrada en otra pantalla.';

            return;
        }

        if ($pedido->estado_comercial === EstadoComercialPedido::PENDIENTE_COBRO) {
            $this->redirect(ChargeOrder::getUrl(['pedido' => $pedido->getKey()]));

            return;
        }

        if (in_array($pedido->estado_comercial, [
            EstadoComercialPedido::CERRADO,
            EstadoComercialPedido::CANCELADO,
        ], true)) {
            $this->feedback = match ($pedido->estado_comercial) {
                EstadoComercialPedido::CANCELADO => 'Este pedido fue cancelado y ya no está disponible para edición.',
                default => 'Este pedido ya fue cerrado y no está disponible para edición.',
            };

            return;
        }

        $this->redirect(OrderEntry::getUrl(['pedido' => $pedido->getKey()]));
    }

    public function cancelarPedido(int $pedidoId): void
    {
        try {
            $pedido = Pedido::query()->findOrFail($pedidoId);
            app(PedidoService::class)->cancelOrder($pedido, auth()->user());
            $this->feedback = 'Pedido cancelado y registrado en auditoría.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function reimprimirTicket(int $pedidoId): void
    {
        try {
            $pedido = Pedido::query()
                ->where('establecimiento_id', $this->establishment()->getKey())
                ->findOrFail($pedidoId);
            $result = app(ReprintTicket::class)->handle($pedido, auth()->user());

            $this->feedback = match ($result->status) {
                QueueTicketResult::NO_PRINTER => 'No hay una impresora de ticket configurada.',
                QueueTicketResult::FAILED => $result->message ?? 'No se pudo reimprimir el ticket.',
                default => 'Ticket reimpreso y encolado para imprimir.',
            };
        } catch (\Throwable $exception) {
            report($exception);
            $this->feedback = 'No se pudo reimprimir el ticket.';
        }
    }

    #[Computed]
    public function orders(): LengthAwarePaginator
    {
        return $this->getOrdersProperty();
    }

    public function getOrdersProperty(): LengthAwarePaginator
    {
        $establishment = $this->establishmentOrNull();

        if (! $establishment) {
            return new LengthAwarePaginator([], 0, 50);
        }

        $states = match ($this->filtro) {
            'abiertos' => [EstadoComercialPedido::ABIERTO->value],
            'pendientes' => [EstadoComercialPedido::PENDIENTE_COBRO->value],
            default => [
                EstadoComercialPedido::ABIERTO->value,
                EstadoComercialPedido::PENDIENTE_COBRO->value,
                EstadoComercialPedido::COBRADO->value,
                EstadoComercialPedido::CERRADO->value,
                EstadoComercialPedido::CANCELADO->value,
            ],
        };

        $code = preg_replace('/\D/', '', trim($this->search));
        $search = trim($this->search);

        return Pedido::query()
            ->where('establecimiento_id', $establishment->getKey())
            ->whereIn('estado_comercial', $states)
            ->where(function ($query): void {
                // Los pedidos ABIERTO sin líneas activas ni pago son borradores
                // abandonados y no deben aparecer en la operación diaria.
                $query
                    ->where('estado_comercial', '!=', EstadoComercialPedido::ABIERTO->value)
                    ->orWhereHas('detalles', fn ($details) => $details->where('estado_linea', EstadoLineaPedido::ACTIVA->value))
                    ->orWhereHas('pago');
            })
            ->when($search !== '', function ($query) use ($search, $code): void {
                $query->where(function ($inner) use ($search, $code): void {
                    $inner->where('numero_seguimiento', 'like', '%'.$search.'%')
                        ->orWhere('nombre_cliente', 'like', '%'.$search.'%')
                        ->orWhere('origen_pedido', 'like', '%'.$search.'%')
                        ->orWhereHas('mesa', fn ($mesaQuery) => $mesaQuery->where('numero', 'like', '%'.$search.'%'));

                    if ($code !== '') {
                        $inner->orWhere('codigo_corto', (int) $code);
                    }
                });
            })
            ->with(['mesa', 'usuario', 'pedidoOrigen:id,codigo_corto', 'detalles'])
            ->orderByDesc('id')
            ->paginate(50);
    }

    public function orderTotal(Pedido $pedido): float
    {
        return (float) $pedido->detalles
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->sum(fn ($detalle): float => (float) $detalle->precio_unitario * (int) $detalle->cantidad);
    }

    public function orderContextLabel(Pedido $pedido): string
    {
        return $pedido->tipo_pedido === TipoPedido::MESA
            ? 'Mesa '.$pedido->mesa?->numero
            : 'Mostrador';
    }

    public function orderItemCount(Pedido $pedido): int
    {
        return (int) $pedido->detalles
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->sum('cantidad');
    }

    public function estadoLabel(Pedido $pedido): string
    {
        return $pedido->estado_comercial?->label() ?? '';
    }

    public function timeLabel(Pedido $pedido): string
    {
        return $pedido->created_at?->format('H:i') ?? '';
    }
}
