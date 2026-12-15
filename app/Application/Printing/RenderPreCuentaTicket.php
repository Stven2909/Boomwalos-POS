<?php

namespace App\Application\Printing;

use App\Enums\EstadoLineaPedido;
use App\Enums\TipoPedido;
use App\Models\ConfiguracionFiscal;
use App\Models\Pedido;
use App\Models\User;

/**
 * Renderiza la Pre-cuenta 80mm para que el cliente revise el detalle de su consumo
 * antes de pasar a pagar. No es comprobante de pago ni documento fiscal.
 */
class RenderPreCuentaTicket
{
    private const WIDTH = 42;

    public function render(Pedido $pedido, User $actor): string
    {
        $pedido->loadMissing(['establecimiento', 'mesa', 'detalles.producto', 'detalles.combo']);

        $configFiscal = ConfiguracionFiscal::query()
            ->where('establecimiento_id', $pedido->establecimiento_id)
            ->first();

        $razonSocial = strtoupper(trim((string) ($configFiscal?->razon_social ?: 'INVERSIONES TICAS S. A. DE C. V.')));
        $nombreComercial = trim((string) ($configFiscal?->nombre_comercial ?: $pedido->establecimiento?->nombre ?: 'Los Boomwalos Restaurante'));
        $nit = trim((string) ($configFiscal?->nit ?? ''));

        $sep = str_repeat('-', self::WIDTH);
        $sepDouble = str_repeat('=', self::WIDTH);

        $lines = [
            $this->center($razonSocial),
        ];

        if ($nombreComercial !== '' && strtoupper($nombreComercial) !== $razonSocial) {
            $lines[] = $this->center($nombreComercial);
        }

        if ($nit !== '') {
            $lines[] = $this->center('NIT: '.$nit);
        }

        $lines[] = $sepDouble;
        $lines[] = $this->center('*** PRE-CUENTA ***');
        $lines[] = $this->center('DOCUMENTO NO FISCAL');
        $lines[] = $this->center('NO ES COMPROBANTE DE PAGO');
        $lines[] = $this->center('NO VALIDO COMO FACTURA');
        $lines[] = $sepDouble;

        $tipoLabel = $pedido->tipo_pedido === TipoPedido::MESA && $pedido->mesa
            ? 'Mesa '.$pedido->mesa->numero
            : $pedido->tipo_pedido->label();

        $lines[] = $this->row('Pedido: #'.$pedido->codigo_corto, $tipoLabel);
        if (filled($pedido->nombre_cliente)) {
            $lines[] = 'Cliente: '.$pedido->nombre_cliente;
        }
        $lines[] = 'Fecha: '.now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i');
        $lines[] = 'Atendio: '.($actor->nombre ?? $actor->email);
        $lines[] = $sep;

        $detallesActivos = $pedido->detalles
            ->filter(fn ($d): bool => $d->estado_linea === EstadoLineaPedido::ACTIVA);

        foreach ($detallesActivos as $detalle) {
            $qty = (int) $detalle->cantidad;
            $nombre = $detalle->combo?->nombre ?? $detalle->producto?->nombre ?? 'Producto';
            $subtotalLinea = round($qty * (float) $detalle->precio_unitario, 2);

            $lines[] = $this->row(
                $this->truncate("{$qty}x {$nombre}", 30),
                $this->money($subtotalLinea),
            );
        }

        $lines[] = $sep;

        $subtotal = $pedido->subtotal();
        $descuento = $pedido->descuentoMonto();
        $propina = $pedido->propinaMonto();
        $total = $pedido->total();

        if ($descuento > 0 || $propina > 0) {
            $lines[] = $this->row('SUBTOTAL:', $this->money($subtotal));
            if ($descuento > 0) {
                $lines[] = $this->row('DESCUENTO ('.$pedido->descuentoLabel().'):', '-'.$this->money($descuento));
            }
            if ($propina > 0) {
                $lines[] = $this->row(strtoupper($pedido->propinaLabel()).':', '+'.$this->money($propina));
            }
        }

        $lines[] = $this->row('TOTAL A PAGAR:', $this->money($total));
        $lines[] = $sepDouble;
        if ($propina > 0) {
            $lines[] = $this->center('Propina voluntaria: puede pedir quitarla.');
        }
        $lines[] = $this->center('Revise su detalle antes de pagar.');
        $lines[] = $this->center('Solicite su factura o CCF en caja.');
        $lines[] = $sep;

        return implode("\n", $lines)."\n";
    }

    private function center(string $text): string
    {
        $trimmed = trim($text);
        $len = mb_strlen($trimmed);

        if ($len >= self::WIDTH) {
            return mb_substr($trimmed, 0, self::WIDTH);
        }

        return str_repeat(' ', (int) floor((self::WIDTH - $len) / 2)).$trimmed;
    }

    private function row(string $left, string $right): string
    {
        $spaces = max(1, self::WIDTH - mb_strlen($left) - mb_strlen($right));

        return $left.str_repeat(' ', $spaces).$right;
    }

    private function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, max(1, $max - 1)).'.';
    }

    private function money(float $amount): string
    {
        return '$'.number_format($amount, 2, '.', ',');
    }
}
