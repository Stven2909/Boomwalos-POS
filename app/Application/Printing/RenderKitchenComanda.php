<?php

namespace App\Application\Printing;

use App\Contracts\BrandingServiceInterface;
use App\Enums\AreaPreparacion;
use App\Enums\TipoPedido;
use App\Models\Pedido;

class RenderKitchenComanda
{
    public function __construct(
        private readonly BrandingServiceInterface $branding,
    ) {}

    public function render(Pedido $pedido, ?iterable $detalles = null, ?AreaPreparacion $area = null): string
    {
        $pedido->loadMissing([
            'establecimiento',
            'mesa',
            'usuario',
            'detalles.producto',
            'detalles.combo',
            'detalles.detallePedidoNotas.notaCocina',
        ]);

        $lineas = [];

        $lineas[] = $area === null ? 'COMANDA' : 'COMANDA A '.mb_strtoupper($area->label());
        $lineas[] = now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i');
        $lineas[] = $this->destino($pedido);
        $lineas[] = 'ORDEN : '.$pedido->codigo_corto;

        $mesero = trim((string) ($pedido->usuario?->nombre ?: $pedido->usuario?->usuario ?: ''));
        if ($mesero !== '') {
            $lineas[] = 'MESERO : '.mb_strtoupper($mesero);
        }

        $cliente = trim((string) ($pedido->nombre_cliente ?? ''));
        if ($cliente !== '') {
            $lineas[] = 'CLIENTE : '.mb_strtoupper($cliente);
        }

        $lineas[] = '<----------------------->';
        $lineas[] = '-------------------------';

        $selectedDetails = $detalles === null ? $pedido->detalles : collect($detalles);

        foreach ($selectedDetails as $detalle) {
            if ($detalle->estado_linea?->value !== 'ACTIVA') {
                continue;
            }

            $detalle->loadMissing(['producto', 'combo', 'detallePedidoNotas.notaCocina']);

            $nombre = $detalle->combo?->nombre ?? $detalle->producto?->nombre ?? 'Producto';
            $lineas[] = sprintf('%-3d %s', (int) $detalle->cantidad, mb_strtoupper($nombre));
            $masaLinea = data_get($detalle->configuracion_producto, 'masa.nombre');

            if (! $detalle->combo_id && $masaLinea) {
                $lineas[] = '    Masa: '.$masaLinea;
            }

            $notaLinea = trim((string) data_get($detalle->configuracion_producto, 'nota', ''));
            if ($notaLinea !== '') {
                $lineas[] = '    '.mb_strtoupper($notaLinea);
            }

            foreach ($detalle->seleccion_combo ?? [] as $grupo) {
                foreach ($grupo['items'] ?? [] as $item) {
                    $cantidadItem = (int) $detalle->cantidad * (int) ($item['cantidad'] ?? 0);
                    $masaItem = data_get($item, 'masa.nombre') ?: $masaLinea;
                    $sufijoMasa = $masaItem ? ' · '.$masaItem : '';
                    $lineas[] = "    - {$cantidadItem} {$item['nombre']}{$sufijoMasa}";
                }
            }

            foreach ($detalle->detallePedidoNotas as $notaDetalle) {
                if ($notaDetalle->notaCocina?->nombre) {
                    $lineas[] = '    * '.mb_strtoupper((string) $notaDetalle->notaCocina->nombre);
                }
            }
        }

        $comentarioGeneral = trim((string) ($pedido->comentario_cocina ?? ''));
        if ($comentarioGeneral !== '') {
            $lineas[] = '-------------------------';
            $lineas[] = 'NOTA: '.mb_strtoupper($comentarioGeneral);
        }

        $lineas[] = '';
        $lineas[] = '<---Última Línea--->';

        return implode("\n", $lineas)."\n";
    }

    private function destino(Pedido $pedido): string
    {
        if ($pedido->mesa) {
            $mesaLabel = 'MESA : '.mb_strtoupper((string) $pedido->mesa->numero);

            return $pedido->tipo_pedido === TipoPedido::PARA_LLEVAR
                ? $mesaLabel.' (PARA LLEVAR)'
                : $mesaLabel;
        }

        return 'PARA LLEVAR : MOSTRADOR';
    }
}
