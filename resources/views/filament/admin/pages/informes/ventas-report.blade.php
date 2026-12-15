<x-filament-panels::page>
    <div class="space-y-6">
        <div class="bw-informe-toolbar">
            <div class="bw-informe-presets">
                <button type="button" wire:click="aplicarPeriodo('hoy')" class="bw-informe-preset-btn {{ $periodoActivo === 'hoy' ? 'is-active' : '' }}">Hoy</button>
                <button type="button" wire:click="aplicarPeriodo('7d')" class="bw-informe-preset-btn {{ $periodoActivo === '7d' ? 'is-active' : '' }}">Últimos 7 días</button>
                <button type="button" wire:click="aplicarPeriodo('mes')" class="bw-informe-preset-btn {{ $periodoActivo === 'mes' ? 'is-active' : '' }}">Este mes</button>
                <button type="button" wire:click="aplicarPeriodo('mes_anterior')" class="bw-informe-preset-btn {{ $periodoActivo === 'mes_anterior' ? 'is-active' : '' }}">Mes anterior</button>
            </div>

            <div class="bw-informe-actions">
                <a href="{{ $this->pdfUrl }}" target="_blank" rel="noopener" class="bw-informe-action-btn bw-informe-action-btn--pdf">
                    Descargar Comprobante PDF
                </a>
                <button type="button" wire:click="imprimirComprobanteTermico" wire:loading.attr="disabled" class="bw-informe-action-btn bw-informe-action-btn--ticket">
                    Imprimir Ticket 80mm
                </button>
            </div>
        </div>

        <form wire:submit="submitForm" class="bw-informe-filter">
            <div class="bw-informe-filter-field">
                <label>Desde</label>
                <input type="date" wire:model="fechaInicio">
            </div>
            <div class="bw-informe-filter-field">
                <label>Hasta</label>
                <input type="date" wire:model="fechaFin">
            </div>
            @if ($showSucursalFilter)
                <div class="bw-informe-filter-field">
                    <label>Sucursal</label>
                    <select wire:model.live="establecimientoId">
                        <option value="">Todas</option>
                        @foreach (app(\App\Contracts\EstablishmentContextInterface::class)->accessible() as $sucursal)
                            <option value="{{ $sucursal->id }}">{{ $sucursal->nombre }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <button type="submit" wire:loading.attr="disabled" class="bw-informe-filter-btn">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11ZM2 9a7 7 0 1 1 12.452 4.391l3.328 3.329a.75.75 0 1 1-1.06 1.06l-3.329-3.328A7 7 0 0 1 2 9Z" clip-rule="evenodd"/></svg>
                Consultar
            </button>
        </form>

        <div class="bw-informe-kpi-grid">
            <div class="bw-informe-kpi">
                <div class="bw-informe-kpi-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818.879.659 1.171-1.671.569.413A7.5 7.5 0 1 0 17.182 8.5H16.5m1.5-3h-1.5m1.5 3h-1.5m-4-3H9m1.5 3H9m1.5 3H9m3-6h.01M12 12h.01M12 15h.01M12 18h.01"/></svg>
                </div>
                <div class="bw-informe-kpi-copy">
                    <span class="bw-informe-kpi-value">${{ number_format($resumen['total_ventas'], 2) }}</span>
                    <span class="bw-informe-kpi-label">Ventas netas</span>
                </div>
            </div>
            <div class="bw-informe-kpi bw-informe-kpi--green">
                <div class="bw-informe-kpi-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z"/></svg>
                </div>
                <div class="bw-informe-kpi-copy">
                    <span class="bw-informe-kpi-value">${{ number_format($financiero['efectivo_mas_caja'] ?? 0, 2) }}</span>
                    <span class="bw-informe-kpi-label">Efectivo + Caja − Gastos</span>
                </div>
            </div>
            <div class="bw-informe-kpi bw-informe-kpi--orange">
                <div class="bw-informe-kpi-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15a2.25 2.25 0 0 1 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25Z"/></svg>
                </div>
                <div class="bw-informe-kpi-copy">
                    <span class="bw-informe-kpi-value">{{ number_format($resumen['cantidad_pedidos']) }} · ${{ number_format($resumen['ticket_promedio'], 2) }}</span>
                    <span class="bw-informe-kpi-label">Pedidos · Ticket promedio</span>
                </div>
            </div>
        </div>

        <div class="bw-informe-section">
            <h3 class="bw-informe-section-title">Resumen financiero: Ventas, Efectivo, Caja y Gastos</h3>
            <div class="bw-informe-table-scroll" tabindex="0" role="region" aria-label="Resumen financiero del período">
                <table class="bw-informe-table">
                    <thead>
                        <tr>
                            <th>Concepto</th>
                            <th>Monto</th>
                            <th>Referencia</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>Ventas brutas</td>
                            <td class="font-semibold">${{ number_format($financiero['ventas_brutas'] ?? 0, 2) }}</td>
                            <td>{{ number_format($financiero['cantidad_pedidos'] ?? 0) }} pedidos cobrados ({{ number_format($financiero['pedidos_anulados'] ?? 0) }} anulados)</td>
                        </tr>
                        <tr>
                            <td>(-) Descuentos aplicados</td>
                            <td class="font-semibold text-red-500">-${{ number_format($financiero['total_descuentos'] ?? 0, 2) }}</td>
                            <td>Descuentos sobre pedidos en el período</td>
                        </tr>
                        <tr>
                            <td class="font-semibold">Ventas netas del período</td>
                            <td class="font-semibold">${{ number_format($financiero['ventas_netas'] ?? 0, 2) }}</td>
                            <td>Efectivo: ${{ number_format($financiero['ventas_efectivo'] ?? 0, 2) }} · Tarjeta: ${{ number_format($financiero['ventas_tarjeta'] ?? 0, 2) }}</td>
                        </tr>
                        <tr>
                            <td>(+) Propinas voluntarias (no gravadas)</td>
                            <td class="font-semibold text-green-600">+${{ number_format($financiero['total_propinas'] ?? 0, 2) }}</td>
                            <td>Total cobrado (Ventas + Propinas): ${{ number_format($financiero['total_cobrado'] ?? ($financiero['ventas_netas'] ?? 0), 2) }}</td>
                        </tr>
                        <tr>
                            <td>(+) Fondo inicial de caja</td>
                            <td class="font-semibold">${{ number_format($financiero['total_fondo_inicial'] ?? 0, 2) }}</td>
                            <td>{{ number_format($financiero['sesiones_cerradas'] ?? 0) }} cierre(s) de caja en el período</td>
                        </tr>
                        <tr>
                            <td>(-) Gastos registrados al cierre</td>
                            <td class="font-semibold text-red-500">-${{ number_format($financiero['total_gastos'] ?? 0, 2) }}</td>
                            <td>{{ count($financiero['gastos'] ?? []) }} gasto(s) de caja</td>
                        </tr>
                        <tr>
                            <td class="font-semibold">Efectivo + Caja − Gastos</td>
                            <td class="font-semibold">${{ number_format($financiero['efectivo_mas_caja'] ?? 0, 2) }}</td>
                            <td>Efectivo neto ventas − gastos: ${{ number_format($financiero['efectivo_neto_periodo'] ?? 0, 2) }}</td>
                        </tr>
                        <tr>
                            <td>Cuadre de cierres (Esperado vs Contado)</td>
                            @php $diffAcum = (float) ($financiero['total_diferencia'] ?? 0); @endphp
                            <td class="font-semibold {{ $diffAcum < 0 ? 'text-red-500' : ($diffAcum > 0 ? 'text-green-600' : '') }}">
                                Dif. {{ $diffAcum > 0 ? '+' : ($diffAcum < 0 ? '-' : '') }}${{ number_format(abs($diffAcum), 2) }}
                            </td>
                            <td>Esperado: ${{ number_format($financiero['total_efectivo_esperado'] ?? 0, 2) }} · Contado: ${{ number_format($financiero['total_efectivo_contado'] ?? 0, 2) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="bw-informe-section">
            <h3 class="bw-informe-section-title">Gastos registrados al cierre ({{ count($financiero['gastos'] ?? []) }})</h3>
            @if (count($financiero['gastos'] ?? []) > 0)
                <div class="bw-informe-table-scroll" tabindex="0" role="region" aria-label="Tabla de gastos del período">
                    <table class="bw-informe-table">
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Concepto</th>
                                <th>Sucursal</th>
                                <th>Registró</th>
                                <th>Monto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($financiero['gastos'] as $gasto)
                                <tr>
                                    <td>{{ $gasto['fecha'] }}</td>
                                    <td>{{ $gasto['concepto'] }}</td>
                                    <td>{{ $gasto['sucursal'] }}</td>
                                    <td>{{ $gasto['usuario'] }}</td>
                                    <td class="font-semibold text-red-500">-${{ number_format($gasto['monto'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="bw-informe-empty">No se registraron gastos de caja en el rango seleccionado.</div>
            @endif
        </div>

        <div class="bw-informe-section">
            <h3 class="bw-informe-section-title">Ventas por método de pago</h3>
            @if (count($metodosPago) > 0)
                <div class="bw-informe-bar-chart">
                    @foreach ($metodosPago as $pago)
                        <div class="bw-informe-bar-row">
                            <div class="bw-informe-bar-name">{{ $pago['metodo_pago'] }} <small>${{ number_format($pago['total'], 2) }}</small></div>
                            <div class="bw-informe-bar-track">
                                <div class="bw-informe-bar-fill" style="width: {{ $pago['porcentaje'] }}%">
                                    <span>{{ $pago['porcentaje'] }}%</span>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="bw-informe-empty">No hay datos de métodos de pago.</div>
            @endif
        </div>

        <div class="bw-informe-section">
            <h3 class="bw-informe-section-title">Top productos</h3>
            @php
                $maxMonto = count($topProductos) > 0 ? max(array_column($topProductos, 'monto_total')) : 0;
            @endphp
            @if ($maxMonto > 0)
                <div class="bw-informe-table-scroll" tabindex="0" role="region" aria-label="Tabla del informe"><table class="bw-informe-table">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Vendidos</th>
                            <th>Total</th>
                            <th style="width: 200px">Proporción</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($topProductos as $prod)
                            <tr>
                                <td>
                                    {{ $prod['nombre'] }}
                                    @if($prod['es_combo'])
                                        <span class="text-xs text-gray-400">(combo)</span>
                                    @endif
                                </td>
                                <td>{{ $prod['cantidad_vendida'] }}</td>
                                <td class="font-semibold">${{ number_format($prod['monto_total'], 2) }}</td>
                                <td>
                                    <div class="bw-informe-progress-track">
                                        <div class="bw-informe-progress-fill" style="width: {{ $maxMonto > 0 ? round(($prod['monto_total'] / $maxMonto) * 100) : 0 }}%"></div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            @else
                <div class="bw-informe-empty">No hay datos en el rango seleccionado.</div>
            @endif
        </div>

        @if ($showSucursalFilter && count($ventasSucursal) > 1)
            @php
                $maxSucursal = max(array_column($ventasSucursal, 'total'));
            @endphp
            <div class="bw-informe-section">
                <h3 class="bw-informe-section-title">Ventas por sucursal</h3>
                <div class="bw-informe-table-scroll" tabindex="0" role="region" aria-label="Tabla del informe"><table class="bw-informe-table">
                    <thead>
                        <tr>
                            <th>Sucursal</th>
                            <th>Total</th>
                            <th style="width: 200px">Proporción</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ventasSucursal as $s)
                            <tr>
                                <td>{{ $s['nombre'] }}</td>
                                <td class="font-semibold">${{ number_format($s['total'], 2) }}</td>
                                <td>
                                    <div class="bw-informe-progress-track">
                                        <div class="bw-informe-progress-fill" style="width: {{ $maxSucursal > 0 ? round(($s['total'] / $maxSucursal) * 100) : 0 }}%"></div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
