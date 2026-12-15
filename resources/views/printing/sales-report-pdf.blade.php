<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Comprobante de Informe de Ventas</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1f2937; line-height: 1.4; }
        .header { border-bottom: 2px solid #111827; padding-bottom: 10px; margin-bottom: 14px; }
        .header-top { width: 100%; border-collapse: collapse; }
        .company-name { font-size: 14px; font-weight: bold; color: #111827; letter-spacing: 0.3px; }
        .company-sub { font-size: 10px; color: #4b5563; margin-top: 2px; }
        .doc-title { font-size: 13px; font-weight: bold; text-align: right; color: #9a3412; }
        .doc-meta { font-size: 9px; text-align: right; color: #4b5563; margin-top: 3px; }
        .meta-bar { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 4px; padding: 8px 10px; margin-bottom: 14px; }
        .meta-table { width: 100%; border-collapse: collapse; }
        .meta-table td { padding: 2px 6px; font-size: 9.5px; }
        .meta-label { color: #6b7280; font-weight: bold; width: 16%; }
        .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 14px; }
        .kpi-card { border: 1px solid #d1d5db; border-radius: 4px; padding: 8px 10px; background: #ffffff; width: 25%; vertical-align: top; }
        .kpi-card.highlight { background: #fff7ed; border-color: #fdba74; }
        .kpi-title { font-size: 8.5px; text-transform: uppercase; color: #6b7280; font-weight: bold; }
        .kpi-value { font-size: 14px; font-weight: bold; color: #111827; margin-top: 3px; }
        .kpi-sub { font-size: 8px; color: #6b7280; margin-top: 2px; }
        h2 { font-size: 11px; color: #111827; border-bottom: 1px solid #d1d5db; padding-bottom: 4px; margin: 14px 0 8px; text-transform: uppercase; letter-spacing: 0.3px; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.data th { background: #f3f4f6; color: #374151; font-weight: bold; text-align: left; padding: 5px 7px; border: 1px solid #d1d5db; font-size: 9px; }
        table.data td { padding: 5px 7px; border: 1px solid #e5e7eb; font-size: 9.5px; }
        table.data tr.total-row td { background: #f9fafb; font-weight: bold; border-top: 2px solid #9ca3af; }
        .num { text-align: right; white-space: nowrap; }
        .neg { color: #b91c1c; }
        .pos { color: #15803d; }
        .two-col { width: 100%; border-collapse: collapse; }
        .two-col > tbody > tr > td { width: 50%; vertical-align: top; padding-right: 8px; }
        .two-col > tbody > tr > td:last-child { padding-right: 0; padding-left: 8px; }
        .signatures { width: 100%; border-collapse: collapse; margin-top: 28px; }
        .signatures td { width: 50%; text-align: center; padding: 0 24px; vertical-align: bottom; }
        .sig-line { border-top: 1px solid #374151; padding-top: 5px; font-size: 9px; color: #374151; margin-top: 32px; }
        .footer { margin-top: 16px; padding-top: 6px; border-top: 1px solid #e5e7eb; font-size: 8px; color: #6b7280; text-align: center; }
    </style>
</head>
<body>
@php
    $razonSocial = strtoupper(trim((string) ($configFiscal?->razon_social ?: 'INVERSIONES TICAS S. A. DE C. V.')));
    $nombreComercial = trim((string) ($configFiscal?->nombre_comercial ?: $establecimiento?->nombre ?: 'Los Boomwalos Restaurante'));
    $nit = trim((string) ($configFiscal?->nit ?? ''));
    $sucursalLabel = $establecimiento?->nombre ?? 'Todas las sucursales accesibles';
    $diff = (float) ($financiero['total_diferencia'] ?? 0);
@endphp

<div class="header">
    <table class="header-top">
        <tr>
            <td>
                <div class="company-name">{{ $razonSocial }}</div>
                @if ($nombreComercial !== '' && strtoupper($nombreComercial) !== $razonSocial)
                    <div class="company-sub">{{ $nombreComercial }}</div>
                @endif
                @if ($nit !== '')
                    <div class="company-sub">NIT: {{ $nit }}</div>
                @endif
            </td>
            <td>
                <div class="doc-title">COMPROBANTE DE INFORME DE VENTAS</div>
                <div class="doc-meta">Documento interno de cuadre y control financiero</div>
                <div class="doc-meta">Emitido: {{ $generadoAt }}</div>
            </td>
        </tr>
    </table>
</div>

<div class="meta-bar">
    <table class="meta-table">
        <tr>
            <td class="meta-label">Período:</td>
            <td>{{ $desde->format('d/m/Y') }} al {{ $hasta->format('d/m/Y') }}</td>
            <td class="meta-label">Sucursal:</td>
            <td>{{ $sucursalLabel }}</td>
        </tr>
        <tr>
            <td class="meta-label">Emitido por:</td>
            <td>{{ $usuario->nombre ?? $usuario->email }}</td>
            <td class="meta-label">Pedidos:</td>
            <td>{{ number_format((int) ($financiero['cantidad_pedidos'] ?? 0)) }} cobrados / {{ number_format((int) ($financiero['pedidos_anulados'] ?? 0)) }} anulados</td>
        </tr>
    </table>
</div>

<table class="kpi-table">
    <tr>
        <td class="kpi-card highlight">
            <div class="kpi-title">Ventas netas</div>
            <div class="kpi-value">${{ number_format((float) ($financiero['ventas_netas'] ?? 0), 2) }}</div>
            <div class="kpi-sub">Brutas: ${{ number_format((float) ($financiero['ventas_brutas'] ?? 0), 2) }}</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-title">Efectivo + Caja − Gastos</div>
            <div class="kpi-value">${{ number_format((float) ($financiero['efectivo_mas_caja'] ?? 0), 2) }}</div>
            <div class="kpi-sub">Efectivo ventas: ${{ number_format((float) ($financiero['ventas_efectivo'] ?? 0), 2) }}</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-title">Gastos de caja</div>
            <div class="kpi-value neg">-${{ number_format((float) ($financiero['total_gastos'] ?? 0), 2) }}</div>
            <div class="kpi-sub">{{ count($financiero['gastos'] ?? []) }} gasto(s) registrados</div>
        </td>
        <td class="kpi-card">
            <div class="kpi-title">Descuentos aplicados</div>
            <div class="kpi-value neg">-${{ number_format((float) ($financiero['total_descuentos'] ?? 0), 2) }}</div>
            <div class="kpi-sub">Ticket prom.: ${{ number_format((float) ($financiero['ticket_promedio'] ?? 0), 2) }}</div>
        </td>
    </tr>
</table>

<table class="two-col">
    <tr>
        <td>
            <h2>Resumen de ventas y métodos de pago</h2>
            <table class="data">
                <thead>
                    <tr>
                        <th>Concepto</th>
                        <th class="num">Monto</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Ventas brutas</td>
                        <td class="num">${{ number_format((float) ($financiero['ventas_brutas'] ?? 0), 2) }}</td>
                    </tr>
                    <tr>
                        <td>(-) Descuentos otorgados</td>
                        <td class="num neg">-${{ number_format((float) ($financiero['total_descuentos'] ?? 0), 2) }}</td>
                    </tr>
                    <tr class="total-row">
                        <td>Total ventas netas</td>
                        <td class="num">${{ number_format((float) ($financiero['ventas_netas'] ?? 0), 2) }}</td>
                    </tr>
                    @if ((float) ($financiero['total_propinas'] ?? 0) > 0)
                        <tr>
                            <td>(+) Propinas voluntarias (no gravadas)</td>
                            <td class="num pos">+${{ number_format((float) ($financiero['total_propinas'] ?? 0), 2) }}</td>
                        </tr>
                        <tr class="total-row">
                            <td>Total cobrado (Ventas + Propinas)</td>
                            <td class="num">${{ number_format((float) ($financiero['total_cobrado'] ?? ($financiero['ventas_netas'] ?? 0)), 2) }}</td>
                        </tr>
                    @endif
                    @foreach ($metodosPago as $pago)
                        <tr>
                            <td>Pago {{ $pago['metodo_pago'] }} ({{ $pago['porcentaje'] }}%)</td>
                            <td class="num">${{ number_format((float) $pago['total'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </td>
        <td>
            <h2>Cuadre de caja, efectivo y gastos</h2>
            <table class="data">
                <thead>
                    <tr>
                        <th>Concepto</th>
                        <th class="num">Monto</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Fondo inicial de caja ({{ (int) ($financiero['sesiones_cerradas'] ?? 0) }} cierres)</td>
                        <td class="num">${{ number_format((float) ($financiero['total_fondo_inicial'] ?? 0), 2) }}</td>
                    </tr>
                    <tr>
                        <td>(+) Ventas cobradas en efectivo</td>
                        <td class="num">${{ number_format((float) ($financiero['ventas_efectivo'] ?? 0), 2) }}</td>
                    </tr>
                    <tr>
                        <td>(-) Gastos registrados en cierres</td>
                        <td class="num neg">-${{ number_format((float) ($financiero['total_gastos'] ?? 0), 2) }}</td>
                    </tr>
                    <tr class="total-row">
                        <td>Efectivo + Caja − Gastos</td>
                        <td class="num">${{ number_format((float) ($financiero['efectivo_mas_caja'] ?? 0), 2) }}</td>
                    </tr>
                    <tr>
                        <td>Esperado en cierres cerrados</td>
                        <td class="num">${{ number_format((float) ($financiero['total_efectivo_esperado'] ?? 0), 2) }}</td>
                    </tr>
                    <tr>
                        <td>Efectivo contado en cierres</td>
                        <td class="num">${{ number_format((float) ($financiero['total_efectivo_contado'] ?? 0), 2) }}</td>
                    </tr>
                    <tr class="total-row">
                        <td>Diferencia acumulada</td>
                        <td class="num {{ $diff < 0 ? 'neg' : ($diff > 0 ? 'pos' : '') }}">
                            {{ $diff > 0 ? '+' : ($diff < 0 ? '-' : '') }}${{ number_format(abs($diff), 2) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </td>
    </tr>
</table>

<h2>Detalle de gastos registrados al cierre</h2>
@if (count($financiero['gastos'] ?? []) > 0)
    <table class="data">
        <thead>
            <tr>
                <th>Fecha</th>
                <th>Sucursal</th>
                <th>Concepto</th>
                <th>Registró</th>
                <th class="num">Monto</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($financiero['gastos'] as $gasto)
                <tr>
                    <td>{{ $gasto['fecha'] }}</td>
                    <td>{{ $gasto['sucursal'] }}</td>
                    <td>{{ $gasto['concepto'] }}</td>
                    <td>{{ $gasto['usuario'] }}</td>
                    <td class="num neg">-${{ number_format((float) $gasto['monto'], 2) }}</td>
                </tr>
            @endforeach
            <tr class="total-row">
                <td colspan="4">Total de gastos del período</td>
                <td class="num neg">-${{ number_format((float) ($financiero['total_gastos'] ?? 0), 2) }}</td>
            </tr>
        </tbody>
    </table>
@else
    <p style="color:#6b7280; margin: 4px 0 10px;">No se registraron gastos de caja en los cierres de este período.</p>
@endif

@if ($sesiones->count() > 0)
    <h2>Sesiones de caja cerradas en el período</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Cierre</th>
                <th>Cerró</th>
                <th class="num">Inicial</th>
                <th class="num">Efectivo</th>
                <th class="num">Tarjeta</th>
                <th class="num">Gastos</th>
                <th class="num">Esperado</th>
                <th class="num">Contado</th>
                <th class="num">Dif.</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($sesiones as $sesion)
                @php $sDiff = (float) ($sesion->diferencia ?? 0); @endphp
                <tr>
                    <td>{{ $sesion->fecha_cierre?->format('d/m/Y H:i') ?? '-' }}</td>
                    <td>{{ $sesion->usuarioCierre?->nombre ?? '-' }}</td>
                    <td class="num">${{ number_format((float) $sesion->monto_inicial, 2) }}</td>
                    <td class="num">${{ number_format((float) $sesion->total_efectivo, 2) }}</td>
                    <td class="num">${{ number_format((float) $sesion->total_tarjeta, 2) }}</td>
                    <td class="num neg">-${{ number_format((float) ($sesion->total_gastos ?? 0), 2) }}</td>
                    <td class="num">${{ number_format((float) $sesion->efectivo_esperado, 2) }}</td>
                    <td class="num">${{ number_format((float) $sesion->efectivo_contado, 2) }}</td>
                    <td class="num {{ $sDiff < 0 ? 'neg' : ($sDiff > 0 ? 'pos' : '') }}">
                        {{ $sDiff > 0 ? '+' : ($sDiff < 0 ? '-' : '') }}${{ number_format(abs($sDiff), 2) }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

@if (count($topProductos) > 0)
    <h2>Principales productos vendidos</h2>
    <table class="data">
        <thead>
            <tr>
                <th>Producto</th>
                <th class="num">Cantidad</th>
                <th class="num">Monto bruto</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($topProductos as $prod)
                <tr>
                    <td>{{ $prod['nombre'] }}@if(!empty($prod['es_combo'])) (combo)@endif</td>
                    <td class="num">{{ $prod['cantidad_vendida'] }}</td>
                    <td class="num">${{ number_format((float) $prod['monto_total'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<table class="signatures">
    <tr>
        <td>
            <div class="sig-line">Elaborado por: {{ $usuario->nombre ?? $usuario->email }}</div>
        </td>
        <td>
            <div class="sig-line">Revisado y aprobado (Gerencia / Administración)</div>
        </td>
    </tr>
</table>

<div class="footer">
    {{ $razonSocial }} · Comprobante interno de control de ventas y caja · Generado automáticamente por Boomwalos POS el {{ $generadoAt }}
</div>
</body>
</html>
