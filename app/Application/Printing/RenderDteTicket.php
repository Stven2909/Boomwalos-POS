<?php

namespace App\Application\Printing;

use App\Models\VentaFiscalPos;
use Illuminate\Support\Carbon;

/**
 * Representación Gráfica impresa del DTE sellado por Hacienda,
 * usada tanto en reimpresión tras contingencia como en reimpresión
 * manual bajo solicitud del cliente (Normativa v2.0 Regla 11, pág. 23).
 */
class RenderDteTicket
{
    public function render(VentaFiscalPos $venta): string
    {
        $venta->loadMissing(['establecimiento.configuracionFiscal', 'cola']);

        $config = $venta->establecimiento?->configuracionFiscal;
        $esContingencia = $venta->cola?->contingencia === true;
        $fecha = $this->fechaCarbon($venta);
        $ambiente = (string) ($venta->ambiente ?: $config?->ambiente ?: '01');
        $consultaUrl = sprintf(
            'https://admin.factura.gob.sv/consultaPublica?ambiente=%s&codGen=%s&fechaEmi=%s',
            urlencode($ambiente),
            urlencode((string) $venta->codigo_generacion),
            urlencode($fecha->format('Y-m-d')),
        );

        $lineas = [];

        $razonSocial = trim((string) ($config?->razon_social ?? ''));
        $nombreComercial = trim((string) ($venta->establecimiento?->nombre ?? ''));

        if ($razonSocial !== '') {
            $lineas[] = mb_strtoupper($razonSocial);
        }

        if ($nombreComercial !== '' && mb_strtoupper($nombreComercial) !== mb_strtoupper($razonSocial)) {
            $lineas[] = mb_strtoupper($nombreComercial);
        }

        if (filled($config?->nit)) {
            $lineas[] = 'NIT: '.trim((string) $config->nit);
        }

        $lineas = array_merge($lineas, [
            'REPRESENTACIÓN GRÁFICA DTE',
            'DOCUMENTO TRIBUTARIO ELECTRÓNICO',
            $esContingencia ? 'EMISIÓN DIFERIDA (CONTINGENCIA)' : 'TRANSMISIÓN PREVIA (NORMAL)',
            'Referencia: '.($venta->referencia ?? '—'),
            str_repeat('-', 32),
            'Código de generación:',
            (string) ($venta->codigo_generacion ?? '—'),
            'Número de control:',
            (string) ($venta->numero_control ?? '—'),
            'Sello de recepción:',
            (string) ($venta->sello_recepcion ?? '—'),
            'Fecha y hora de emisión: '.$fecha->format('d/m/Y H:i'),
            'Total: $'.number_format((float) $venta->monto_total, 2),
            str_repeat('-', 32),
            'QR_URL: '.$consultaUrl,
            'Documento aceptado por el Ministerio de Hacienda.',
            'Conserve este comprobante.',
            str_repeat('-', 32),
        ]);

        return implode("\n", $lineas)."\n";
    }

    private function fechaCarbon(VentaFiscalPos $venta): Carbon
    {
        $fecha = $venta->fecha_emision ?? $venta->created_at;

        if ($fecha instanceof \DateTimeInterface) {
            return Carbon::instance($fecha)->setTimezone('America/El_Salvador');
        }

        return now()->setTimezone('America/El_Salvador');
    }
}
