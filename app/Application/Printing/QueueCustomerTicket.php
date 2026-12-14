<?php

namespace App\Application\Printing;

use App\Contracts\CustomerTicketDispatcherInterface;
use App\Enums\EstadoImpresion;
use App\Enums\TipoImpresora;
use App\Enums\TipoTrabajoImpresion;
use App\Models\Impresora;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\TrabajoImpresion;
use App\Models\User;

class QueueCustomerTicket implements CustomerTicketDispatcherInterface
{
    public function __construct(
        private readonly RenderCustomerTicket $renderer,
    ) {}

    public function dispatch(Pedido $pedido, Pago $pago, User $actor): QueueTicketResult
    {
        return $this->handle($pedido, $pago, $actor);
    }

    public function handle(Pedido $pedido, Pago $pago, User $actor, array $fiscal = []): QueueTicketResult
    {
        $printer = Impresora::buscar(TipoImpresora::TICKET, $pedido->establecimiento_id);

        if (! $printer) {
            return QueueTicketResult::noPrinter();
        }

        $originalUid = $this->originalUid($printer->getKey(), $pedido->getKey());

        $trabajo = TrabajoImpresion::firstOrCreate(
            ['original_uid' => $originalUid],
            [
                'impresora_id' => $printer->getKey(),
                'pedido_id' => $pedido->getKey(),
                'tipo_trabajo' => TipoTrabajoImpresion::TICKET,
                'estado' => EstadoImpresion::PENDIENTE,
                'contenido' => $this->renderContent($pedido, $pago, $actor, $fiscal),
            ],
        );

        return QueueTicketResult::created($trabajo);
    }

    public function renderContent(Pedido $pedido, Pago $pago, User $actor, array $fiscal = []): string
    {
        return $this->renderer->render($pedido, $pago, $actor, $fiscal);
    }

    protected function originalUid(int $printerId, int $pedidoId): string
    {
        return hash('sha256', $printerId.'|'.$pedidoId.'|'.TipoTrabajoImpresion::TICKET->value);
    }
}
