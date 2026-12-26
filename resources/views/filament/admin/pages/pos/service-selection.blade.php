<x-filament-panels::page>
    <div class="bw-pos-page bw-pos-service-page">
        @include('filament.admin.components.pos-header', [
            'backUrl' => \App\Filament\Pages\Dashboard::getUrl(),
            'backLabel' => 'Menú',
            'centerLabel' => $this->operationContext(),
            'rightLabel' => $this->actorName(),
            'showGavetaButton' => true,
        ])

        <main class="bw-pos-service-main">
            <section class="bw-pos-service-intro" aria-labelledby="service-title">
                <span class="bw-pos-step-label">PUNTO DE VENTA</span>
                <h1 id="service-title">¿Cómo será este pedido?</h1>
                <p>Selecciona el flujo autorizado para esta sucursal.</p>
            </section>

            @foreach ($this->cashAlerts as $alert)
                <div class="bw-pos-cash-alert is-{{ $alert['tipo'] }}" role="{{ $alert['tipo'] === 'error' ? 'alert' : 'warning' }}">
                    <x-heroicon-o-exclamation-triangle class="h-5 w-5" />
                    <div>
                        <strong>{{ $alert['titulo'] }}</strong>
                        <span>{{ $alert['mensaje'] }}</span>
                    </div>
                </div>
            @endforeach

            @php
                $flow = $this->flowSettings;
                $turnoSales = $this->turnoSales;
                $daySales = $this->daySales;
                $moneda = $this->simboloMoneda;
                $openCount = $this->openCount;
                $pendingCount = $this->pendingCount;
                $cashState = $this->cashState;
                $turnoExpensesTotal = $cashState ? $this->turnoExpensesTotal : 0;
                $turnoExpenses = ($cashState && $expenseModalOpen) ? $this->turnoExpenses : [];
            @endphp

            <section class="bw-pos-sales-summary" aria-label="Resumen de ventas">
                <div class="bw-pos-sales-stat">
                    <span>Ventas del turno</span>
                    <strong>
                        @if ($turnoSales === null)
                            —
                        @else
                            {{ $moneda }}{{ number_format((float) $turnoSales, 2, '.', ',') }}
                        @endif
                    </strong>
                </div>
                <div class="bw-pos-sales-stat">
                    <span>Ventas del día</span>
                    <strong>{{ $moneda }}{{ number_format((float) $daySales, 2, '.', ',') }}</strong>
                </div>
                @if ($cashState)
                    <button type="button" wire:click="openExpenseModal" class="bw-pos-sales-stat bw-pos-sales-stat-action">
                        <span>Reportar gasto</span>
                        <strong>
                            @if ($turnoExpensesTotal > 0)
                                -{{ $moneda }}{{ number_format($turnoExpensesTotal, 2, '.', ',') }}
                            @else
                                + Agregar
                            @endif
                        </strong>
                    </button>
                @endif
            </section>

            <section
                class="bw-pos-service-options bw-pos-service-options-five {{ ($flow->mostradorPrepago xor $flow->mesaPostpago) ? 'has-single-flow' : '' }}"
                aria-label="Acciones del punto de venta"
            >
                @if ($flow->mostradorPrepago)
                <button type="button" wire:click="startNewOrder" class="bw-pos-service-card bw-pos-service-primary bw-pos-service-flow bw-pos-service-flow-counter {{ $flow->predeterminado === \App\Enums\FlujoPos::MOSTRADOR_PREPAGO ? 'is-default' : '' }}">
                    <span class="bw-pos-service-icon" aria-hidden="true">
                        <x-heroicon-o-plus-circle class="h-9 w-9" />
                    </span>
                    <strong>Mostrador</strong>
                    <span>Tomar pedido · cobrar ahora · enviar comanda</span>
                </button>
                @endif

                <button type="button" wire:click="openOrderSearch" class="bw-pos-service-card bw-pos-service-secondary bw-pos-service-utility bw-pos-service-search">
                    <span class="bw-pos-service-icon" aria-hidden="true">
                        <x-heroicon-o-magnifying-glass class="h-9 w-9" />
                    </span>
                    <strong>Consultar pedido</strong>
                    <span>
                        {{ $openCount > 0 ? 'Pedidos abiertos' : 'Sin pedidos abiertos' }}
                        @if ($openCount > 0)
                            <b class="bw-pos-pending-badge">{{ $openCount }}</b>
                        @endif
                    </span>
                </button>

                @if ($flow->mesaPostpago)
                <button type="button" wire:click="openTables" class="bw-pos-service-card bw-pos-service-primary bw-pos-service-flow bw-pos-service-flow-table {{ $flow->predeterminado === \App\Enums\FlujoPos::MESA_POSTPAGO ? 'is-default' : '' }}">
                    <span class="bw-pos-service-icon" aria-hidden="true">
                        <x-heroicon-o-table-cells class="h-9 w-9" />
                    </span>
                    <strong>Comer aquí</strong>
                    <span>Tomar pedido · enviar a cocina · cobrar después</span>
                </button>
                @endif

                <button type="button" wire:click="openPendingList" class="bw-pos-service-card bw-pos-service-secondary bw-pos-service-utility bw-pos-service-pending">
                    <span class="bw-pos-service-icon" aria-hidden="true">
                        <x-heroicon-o-banknotes class="h-9 w-9" />
                    </span>
                    <strong>Pedidos por cobrar</strong>
                    <span>
                        {{ $pendingCount > 0 ? 'Pendientes en caja' : 'Sin pendientes en caja' }}
                        @if ($pendingCount > 0)
                            <b class="bw-pos-pending-badge">{{ $pendingCount }}</b>
                        @endif
                    </span>
                </button>

                <button type="button" wire:click="openCashState" class="bw-pos-service-card bw-pos-service-secondary bw-pos-service-utility bw-pos-service-cash">
                    <span class="bw-pos-service-icon" aria-hidden="true">
                        <x-heroicon-o-wallet class="h-9 w-9" />
                    </span>
                    <strong>Estado de caja</strong>
                    <span>
                        @if ($cashState)
                            Turno activo · abierta {{ $cashState['fecha_apertura']?->format('H:i') }}
                        @else
                            Sin turno activo · abrir caja
                        @endif
                    </span>
                </button>
            </section>

            @if ($feedback)
                <div class="bw-pos-feedback is-success" role="status">
                    <x-heroicon-o-check-circle class="h-5 w-5" />
                    <span>{{ $feedback }}</span>
                </div>
            @endif

        </main>

        @if ($expenseModalOpen)
            <div class="bw-pos-combo-modal" role="dialog" aria-modal="true" aria-labelledby="shift-expense-title">
                <button type="button" class="bw-pos-combo-backdrop" wire:click="closeExpenseModal" aria-label="Cerrar"></button>
                <section class="bw-pos-numpad-dialog bw-pos-customer-dialog">
                    <header class="bw-pos-numpad-dialog-header">
                        <div>
                            <span class="bw-pos-step-label">CAJA · SALIDA DE EFECTIVO</span>
                            <h2 id="shift-expense-title">Reportar gasto del turno</h2>
                            <p>Queda registrado en el turno actual y se restará automáticamente del efectivo esperado al cerrar caja.</p>
                        </div>
                        <button type="button" wire:click="closeExpenseModal" class="bw-pos-dialog-close" aria-label="Cerrar">
                            <x-heroicon-o-x-mark class="h-6 w-6" />
                        </button>
                    </header>

                    @if ($gastoError)
                        <div class="bw-pos-feedback is-error" role="alert">{{ $gastoError }}</div>
                    @endif

                    <div class="bw-pos-ccf-form-grid">
                        <label class="bw-pos-ccf-field">
                            <span>Concepto *</span>
                            <input
                                type="text"
                                wire:model="gastoConcepto"
                                maxlength="150"
                                placeholder="Ej: Hielo, gas, bolsas, tortillas"
                                class="bw-pos-compact-input"
                                autocomplete="off"
                            >
                        </label>
                        <label class="bw-pos-ccf-field">
                            <span>Monto ({{ $this->simboloMoneda }}) *</span>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                wire:model="gastoMonto"
                                placeholder="0.00"
                                class="bw-pos-compact-input"
                                autocomplete="off"
                            >
                        </label>
                        <label class="bw-pos-ccf-field is-span-2">
                            <span>Observación (opcional)</span>
                            <input
                                type="text"
                                wire:model="gastoObservacion"
                                maxlength="250"
                                placeholder="Detalle o número de recibo"
                                class="bw-pos-compact-input"
                                autocomplete="off"
                            >
                        </label>
                    </div>

                    @if ($turnoExpenses !== [])
                        <div class="bw-cash-expenses-box" style="margin-top: 12px;">
                            <div class="bw-cash-expenses-head">
                                <h3>Gastos ya reportados en este turno</h3>
                                <span class="bw-cash-expenses-total">-{{ $moneda }}{{ number_format($turnoExpensesTotal, 2, '.', ',') }}</span>
                            </div>
                            <ul class="bw-cash-expenses-list">
                                @foreach ($turnoExpenses as $item)
                                    <li wire:key="turno-gasto-{{ $item['id'] }}" class="bw-cash-expense-item">
                                        <span>{{ $item['concepto'] }} <small>({{ $item['hora'] }} · {{ $item['usuario'] }})</small></span>
                                        <strong>-{{ $moneda }}{{ number_format($item['monto'], 2, '.', ',') }}</strong>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <footer class="bw-pos-numpad-dialog-footer bw-pos-customer-footer">
                        <button type="button" wire:click="closeExpenseModal" class="bw-pos-secondary-button">Cancelar</button>
                        <button type="button" wire:click="saveShiftExpense" class="bw-pos-primary-button">
                            <x-heroicon-o-check class="h-5 w-5" />
                            <span>Registrar gasto</span>
                        </button>
                    </footer>
                </section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
