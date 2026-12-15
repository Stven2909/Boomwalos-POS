<?php

namespace App\Application\Printing;

use App\Contracts\BrandingServiceInterface;
use App\Enums\MetodoPago;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Support\Carbon;

class RenderCustomerTicket
{
    public function __construct(
        private readonly BrandingServiceInterface $branding,
    ) {}

    public function render(Pedido $pedido, Pago $pago, User $actor, array $fiscal = []): string
    {
        $pedido->loadMissing([
            'establecimiento.configuracionFiscal',
            'mesa',
            'detalles.producto',
            'detalles.combo',
            'detalles.detallePedidoNotas.notaCocina',
        ]);

        $configFiscal = $pedido->establecimiento?->configuracionFiscal;
        $enContingencia = ($fiscal['contingencia'] ?? false) === true;

        $lineas = [];

        $razonSocial = trim((string) ($configFiscal?->razon_social ?? ''));
        $nombreComercial = $this->establecimiento($pedido);

        if ($razonSocial !== '') {
            $lineas[] = mb_strtoupper($razonSocial);
        }

        if ($nombreComercial !== '' && mb_strtoupper($nombreComercial) !== mb_strtoupper($razonSocial)) {
            $lineas[] = $nombreComercial;
        }

        if (filled($configFiscal?->nit)) {
            $lineas[] = 'NIT: '.trim((string) $configFiscal->nit);
        }

        $lineas[] = 'COMPROBANTE DE PAGO';
        $lineas[] = 'DOCUMENTO NO FISCAL';
        $lineas[] = $this->destino($pedido);
        $lineas[] = 'Pedido: '.($pedido->codigo_corto ?? $pedido->numero_seguimiento);
        $lineas[] = 'Fecha: '.now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i');
        $lineas[] = 'Transmisión: '.($enContingencia ? 'Diferida / Contingencia' : 'Previa / Normal');
        $lineas[] = str_repeat('-', 32);

        foreach ($pedido->detalles as $detalle) {
            if ($detalle->estado_linea?->value !== 'ACTIVA') {
                continue;
            }

            $nombre = $detalle->combo?->nombre ?? $detalle->producto?->nombre ?? 'Producto';
            $precio = number_format((float) $detalle->precio_unitario, 2);
            $lineas[] = "{$detalle->cantidad} x {$nombre}  \${$precio}";
            $masaLinea = data_get($detalle->configuracion_producto, 'masa.nombre');

            if (! $detalle->combo_id && $masaLinea) {
                $lineas[] = '  Masa: '.$masaLinea;
            }

            foreach ($detalle->seleccion_combo ?? [] as $grupo) {
                foreach ($grupo['items'] ?? [] as $item) {
                    $cantidadItem = (int) $detalle->cantidad * (int) ($item['cantidad'] ?? 0);
                    $masaItem = data_get($item, 'masa.nombre') ?: $masaLinea;
                    $sufijoMasa = $masaItem ? ' · '.$masaItem : '';
                    $lineas[] = "  - {$cantidadItem} {$item['nombre']}{$sufijoMasa}";
                }
            }

            foreach ($detalle->detallePedidoNotas as $notaDetalle) {
                if ($notaDetalle->notaCocina?->nombre) {
                    $lineas[] = "  * {$notaDetalle->notaCocina->nombre}";
                }
            }
        }

        $lineas[] = str_repeat('-', 32);
        $descuentoMonto = $pedido->descuentoMonto();
        $propinaMonto = $pedido->propinaMonto();
        if ($descuentoMonto > 0.0 || $propinaMonto > 0.0) {
            $lineas[] = 'SUBTOTAL  $'.number_format($pedido->subtotal(), 2);
            if ($descuentoMonto > 0.0) {
                $labelDesc = $pedido->descuentoLabel();
                $sufijo = $labelDesc ? " ({$labelDesc})" : '';
                $lineas[] = "DESCUENTO{$sufijo} -$".number_format($descuentoMonto, 2);
            }
            if ($propinaMonto > 0.0) {
                $lineas[] = strtoupper($pedido->propinaLabel()).'  +$'.number_format($propinaMonto, 2);
            }
        }
        $lineas[] = 'TOTAL  $'.number_format($pedido->total(), 2);
        $lineas[] = 'PAGO   '.$pago->metodo_pago->label();

        if ($pago->metodo_pago === MetodoPago::EFECTIVO) {
            $lineas[] = 'RECIBIDO $'.number_format((float) $pago->monto_recibido, 2);
            $lineas[] = 'CAMBIO  $'.number_format((float) $pago->cambio_devuelto, 2);
        }

        $lineas[] = '';
        $lineas[] = 'ATENDIDO POR: '.$actor->nombre;

        if ($enContingencia) {
            $lineas[] = str_repeat('-', 32);
            $lineas[] = 'COMPROBANTE TRANSITORIO';
            $lineas[] = 'MODELO DE FACTURACIÓN: DIFERIDO';
            $lineas[] = 'TIPO DE TRANSMISIÓN: POR CONTINGENCIA';

            if (! empty($fiscal['codigo_generacion'])) {
                $lineas[] = 'Código de generación: '.$fiscal['codigo_generacion'];
            }

            $lineas[] = 'Fecha y hora de emisión: '.$this->fechaEmision($fiscal['fecha_emision'] ?? null);
            $lineas[] = 'Este comprobante no sustituye al Documento';
            $lineas[] = 'Tributario Electrónico. Conserve este ticket;';
            $lineas[] = 'el DTE firmado se le entregará al restablecerse';
            $lineas[] = 'el servicio de transmisión.';
        }

        $footer = $this->branding->ticketFooter();
        if ($footer) {
            $lineas[] = $footer;
        }

        $portalUrl = (string) config('fiscal.portal_url', 'https://boomwalos.vercel.app');
        $tracking = $pedido->numero_seguimiento ?: ($pedido->codigo_corto ? (string) $pedido->codigo_corto : (string) $pedido->getKey());
        $urlFactura = rtrim($portalUrl, '/').'/?tracking='.urlencode($tracking);
        $correoCliente = trim((string) $pedido->correo_cliente);

        $lineas[] = str_repeat('-', 32);
        $lineas[] = 'FACTURA ELECTRONICA EN PROCESO';

        if ($correoCliente !== '') {
            $lineas[] = 'Se enviará a: '.$correoCliente;
        } else {
            $lineas[] = 'Factura emitida · Descárgala con este QR';
        }

        $lineas[] = 'Escanea el QR para consultar y descargar PDF/JSON:';
        $lineas[] = rtrim($portalUrl, '/');
        $lineas[] = 'Tracking: '.$tracking;
        $lineas[] = 'QR_URL: '.$urlFactura;
        $lineas[] = str_repeat('-', 32);
        $lineas[] = '¡GRACIAS POR SU PREFERENCIA!';

        return implode("\n", $lineas)."\n";
    }

    private function fechaEmision(?string $iso): string
    {
        try {
            return Carbon::parse($iso ?? now())
                ->setTimezone('America/El_Salvador')
                ->format('d/m/Y H:i');
        } catch (\Throwable) {
            return now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i');
        }
    }

    private function establecimiento(Pedido $pedido): string
    {
        return mb_strtoupper($pedido->establecimiento?->nombre ?: 'POS');
    }

    private function destino(Pedido $pedido): string
    {
        return $pedido->mesa
            ? 'MESA '.$pedido->mesa->numero
            : 'PARA LLEVAR · MOSTRADOR';
    }
}
