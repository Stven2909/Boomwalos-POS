<x-filament-panels::page>
    <div
        class="bw-pos-page bw-pos-charge-page"
        x-data="{
            manualOpen: false,
            emailPadOpen: false,
            emailDraft: @js((string) $correoCliente),
            openEmailPad() {
                this.emailDraft = $wire.correoCliente ?? '';
                this.emailPadOpen = true;
            },
            appendEmail(chunk) {
                if ((this.emailDraft + chunk).length <= 100) {
                    this.emailDraft += chunk;
                }
            },
            backspaceEmail() {
                this.emailDraft = this.emailDraft.slice(0, -1);
            },
            applyEmailPad() {
                $wire.set('correoCliente', this.emailDraft.trim().toLowerCase());
                this.emailPadOpen = false;
            }
        }"
        @keydown.window.escape="manualOpen = false; emailPadOpen = false"
    >
        @include('filament.admin.components.pos-header', [
            'backUrl' => $this->backUrl(),
            'backLabel' => $pedido->origen_pedido?->value === \App\Enums\OrigenPedido::DISPOSITIVO->value ? 'Pendientes' : 'Pedido',
            'centerLabel' => $pedido->mesa
                ? 'MESA ' . $pedido->mesa->numero . ' · COBRO'
                : 'PARA LLEVAR · COBRO',
            'rightLabel' => 'PASO 4 DE 5 · COBRAR',
            'showGavetaButton' => true,
        ])

        <main class="bw-pos-charge-main">
            <section class="bw-pos-charge-content" aria-labelledby="charge-title">
                <div class="bw-pos-charge-heading {{ $pedido->esCuentaSeparada() ? 'is-split-account' : '' }}">
                    <div>
                        <div class="bw-pos-charge-title-row">
                            <h1 id="charge-title">Cobrar cuenta</h1>
                            @if ($pedido->esCuentaSeparada())
                                <span class="bw-pos-split-badge">
                                    <x-heroicon-o-arrows-right-left class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    <span>{{ $pedido->etiquetaCuentaSeparada() }}</span>
                                </span>
                            @endif
                        </div>
                        <p>
                            {{ $pedido->mesa ? 'Mesa ' . $pedido->mesa->numero : 'Pedido para llevar' }}
                            @if ($pedido->codigoCortoLabel())
                                · {{ $pedido->codigoCortoLabel() }}
                            @endif
                        </p>
                        @if (filled($pedido->nombre_cliente))
                            <p class="bw-pos-charge-customer">
                                <x-heroicon-o-user class="h-4 w-4" aria-hidden="true" />
                                Cliente: {{ $pedido->nombre_cliente }}
                            </p>
                        @endif
                    </div>
                    <span class="bw-pos-order-tracking">{{ $pedido->numero_seguimiento }}</span>
                </div>

                @if ($this->otherMesaOrders->isNotEmpty())
                    <div class="bw-pos-sibling-orders" aria-label="Otras cuentas en esta mesa">
                        <span class="bw-pos-sibling-label">Otras cuentas en Mesa {{ $pedido->mesa?->numero }}:</span>
                        <div class="bw-pos-sibling-chips">
                            @foreach ($this->otherMesaOrders as $otherOrder)
                                <a
                                    href="{{ $otherOrder->estado_comercial === \App\Enums\EstadoComercialPedido::PENDIENTE_COBRO
                                        ? \App\Filament\Pages\Pos\ChargeOrder::getUrl(['pedido' => $otherOrder->getKey()])
                                        : \App\Filament\Pages\Pos\OrderEntry::getUrl(['pedido' => $otherOrder->getKey()]) }}"
                                    class="bw-pos-sibling-chip {{ $otherOrder->esCuentaSeparada() ? 'is-split' : '' }}"
                                >
                                    <span>{{ $otherOrder->codigoCortoLabel() ?: '#' . $otherOrder->getKey() }}</span>
                                    @if ($otherOrder->esCuentaSeparada())
                                        <span class="bw-pos-split-mini-tag">Separada</span>
                                    @endif
                                    @if (filled($otherOrder->nombre_cliente))
                                        <span>· {{ $otherOrder->nombre_cliente }}</span>
                                    @endif
                                    <b>{{ $this->money($otherOrder->total()) }}</b>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                <!-- BLOQUE FISCAL COMPACTO: FACTURA (01) / CRÉDITO FISCAL (03) + CORREO OPCIONAL -->
                <section class="bw-pos-fiscal-card" aria-label="Documento fiscal y correo del cliente">
                    <div class="bw-pos-fiscal-top">
                        <span class="bw-pos-fiscal-label">¿Factura o Crédito Fiscal?</span>
                        <div class="bw-pos-dte-toggle" role="radiogroup" aria-label="Tipo de documento fiscal">
                            <button
                                type="button"
                                wire:click="seleccionarTipoDte('01')"
                                class="bw-pos-dte-option {{ $tipoDte === '01' ? 'is-selected' : '' }}"
                                role="radio"
                                aria-checked="{{ $tipoDte === '01' ? 'true' : 'false' }}"
                            >
                                Factura (01)
                            </button>
                            <button
                                type="button"
                                wire:click="seleccionarTipoDte('03')"
                                class="bw-pos-dte-option {{ $tipoDte === '03' ? 'is-selected' : '' }}"
                                role="radio"
                                aria-checked="{{ $tipoDte === '03' ? 'true' : 'false' }}"
                            >
                                Crédito Fiscal (03)
                            </button>
                        </div>
                    </div>

                    <div class="bw-pos-email-row">
                        <label class="bw-pos-email-input-wrap" for="charge-email-input">
                            <x-heroicon-o-envelope class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <input
                                id="charge-email-input"
                                type="email"
                                wire:model.blur="correoCliente"
                                maxlength="100"
                                autocomplete="off"
                                placeholder="Correo del cliente (opcional · 6 a 100 caracteres)"
                                class="bw-pos-email-input"
                            >
                        </label>
                        <button type="button" @click="openEmailPad()" class="bw-pos-email-btn" title="Abrir teclado táctil para correo">
                            <x-heroicon-o-pencil-square class="h-4 w-4" aria-hidden="true" />
                            <span>Teclado</span>
                        </button>
                        <button type="button" wire:click="limpiarCorreo" class="bw-pos-email-btn is-clear" title="Cobrar sin correo (el cliente descarga por QR)">
                            Sin correo
                        </button>
                    </div>
                    <p class="bw-pos-fiscal-hint">
                        @if (trim($correoCliente) !== '')
                            Se enviará PDF y JSON al correo ingresado y quedará disponible con el QR del comprobante.
                        @else
                            Opcional: sin correo el DTE se emite igual y el cliente descarga PDF/JSON con el QR.
                        @endif
                    </p>

                    @if ($tipoDte === '03')
                        <div class="bw-pos-ccf-box">
                            @if ($this->ccfCompleto)
                                <div class="bw-pos-ccf-selected">
                                    <div class="bw-pos-ccf-selected-info">
                                        <strong>{{ $ccf['nombre'] }}</strong>
                                        <span>NIT {{ $ccf['nit'] }} · NRC {{ $ccf['nrc'] }} · Distrito {{ $ccf['distrito'] }}</span>
                                    </div>
                                    <div class="bw-pos-ccf-selected-actions">
                                        <button type="button" wire:click="abrirModalCcf" class="bw-pos-email-btn">Editar</button>
                                        <button type="button" wire:click="limpiarContribuyente" class="bw-pos-email-btn is-clear">Quitar</button>
                                    </div>
                                </div>
                            @else
                                <div class="bw-pos-ccf-search-row">
                                    <div class="bw-pos-email-input-wrap">
                                        <x-heroicon-o-magnifying-glass class="h-4 w-4 shrink-0" aria-hidden="true" />
                                        <input
                                            type="search"
                                            wire:model.live.debounce.200ms="busquedaContribuyente"
                                            placeholder="Buscar contribuyente frecuente por NIT, NRC o nombre..."
                                            class="bw-pos-email-input"
                                            aria-label="Buscar contribuyente frecuente"
                                        >
                                    </div>
                                    <button type="button" wire:click="abrirModalCcf" class="bw-pos-email-btn is-primary">
                                        <x-heroicon-o-plus class="h-4 w-4" aria-hidden="true" />
                                        <span>Nuevo CCF</span>
                                    </button>
                                </div>

                                @if ($this->contribuyentesSugeridos->isNotEmpty())
                                    <div class="bw-pos-ccf-results" role="list" aria-label="Contribuyentes frecuentes">
                                        @foreach ($this->contribuyentesSugeridos as $contribuyente)
                                            <button
                                                type="button"
                                                wire:key="ccf-{{ $contribuyente->getKey() }}"
                                                wire:click="seleccionarContribuyente({{ $contribuyente->getKey() }})"
                                                class="bw-pos-ccf-result-item"
                                            >
                                                <strong>{{ $contribuyente->nombre }}</strong>
                                                <span>NIT {{ $contribuyente->nit }} · NRC {{ $contribuyente->nrc }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                @else
                                    <p class="bw-pos-fiscal-hint">
                                        No hay coincidencias. Usa <strong>Nuevo CCF</strong> si el cliente trae sus datos completos (incluyendo distrito) o refiere a administración antes de cerrar la venta.
                                    </p>
                                @endif
                            @endif
                        </div>
                    @elseif ($this->requiereIdentificacion)
                        <div class="bw-pos-art119-box" role="region" aria-label="Identificación obligatoria del receptor">
                            <p class="bw-pos-art119-title">
                                <x-heroicon-o-exclamation-triangle class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span>Identificación obligatoria (Art. 119 CT): ingresa nombre y DUI o NIT del cliente.</span>
                            </p>
                            <div class="bw-pos-art119-grid">
                                <input
                                    type="text"
                                    wire:model.blur="identificacionNombre"
                                    maxlength="120"
                                    placeholder="Nombre completo del cliente"
                                    class="bw-pos-compact-input"
                                    aria-label="Nombre completo del cliente"
                                >
                                <input
                                    type="text"
                                    wire:model.blur="identificacionDocumento"
                                    maxlength="20"
                                    placeholder="DUI o NIT del cliente"
                                    class="bw-pos-compact-input"
                                    aria-label="DUI o NIT del cliente"
                                >
                            </div>
                        </div>
                    @endif
                </section>

                <div class="bw-pos-charge-lines" aria-label="Productos de la cuenta">
                    @forelse ($this->activeDetails as $line)
                        <article class="bw-pos-charge-line">
                            <div>
                                <strong>{{ $line->combo?->nombre ?? $line->producto?->nombre }}</strong>
                                @if ($line->combo_id)
                                    <span>{{ $this->comboLineSummary($line) }}</span>
                                @endif
                                @if (data_get($line->configuracion_producto, 'masa.nombre'))
                                    <span>Masa: {{ data_get($line->configuracion_producto, 'masa.nombre') }}</span>
                                @endif
                                <small>{{ $line->cantidad }} × {{ $this->money($line->precio_unitario) }}</small>
                            </div>
                            <b>{{ $this->money((float) $line->precio_unitario * $line->cantidad) }}</b>
                        </article>
                    @empty
                        <div class="bw-pos-empty-state">
                            <x-heroicon-o-receipt-percent class="h-8 w-8" />
                            <strong>La cuenta no tiene productos activos.</strong>
                        </div>
                    @endforelse
                </div>

                @if (! $this->isReadyToCharge)
                    <div class="bw-pos-feedback is-error" role="alert">
                        <x-heroicon-o-exclamation-triangle class="h-5 w-5" />
                        La cuenta no tiene productos activos para cobrar.
                    </div>
                @else
                    <div class="bw-pos-charge-note {{ $this->hasPendingKitchenLines ? 'is-warning' : 'is-ready' }}">
                        @if ($this->hasPendingKitchenLines)
                            <x-heroicon-o-printer class="h-5 w-5" />
                            <span>Al cobrar, solo los productos pendientes se enviarán a cocina.</span>
                        @else
                            <x-heroicon-o-check-circle class="h-5 w-5" />
                            <span>La comanda ya fue enviada. El cobro no repetirá productos en cocina.</span>
                        @endif
                    </div>
                @endif
            </section>

            <aside class="bw-pos-charge-panel" aria-labelledby="payment-title">
                @if ($this->descuentoMonto > 0 || $this->propinaMonto > 0)
                    <div class="bw-pos-discount-summary">
                        <div class="bw-pos-discount-row">
                            <span>Subtotal</span>
                            <span>{{ $this->money($this->subtotal) }}</span>
                        </div>
                        @if ($this->descuentoMonto > 0)
                            <div class="bw-pos-discount-row is-discount">
                                <span>Descuento ({{ $pedido->descuentoLabel() }})</span>
                                <strong>-{{ $this->money($this->descuentoMonto) }}</strong>
                            </div>
                        @endif
                        @if ($this->propinaMonto > 0)
                            <div class="bw-pos-discount-row bw-pos-tip-row">
                                <span>{{ $pedido->propinaLabel() }}</span>
                                <strong>+{{ $this->money($this->propinaMonto) }}</strong>
                            </div>
                        @endif
                        @if (filled($pedido->descuento_motivo))
                            <small class="bw-pos-discount-reason">{{ $pedido->descuento_motivo }}</small>
                        @endif
                    </div>
                @endif

                <div class="bw-pos-charge-total">
                    <span>Total</span>
                    <strong>{{ $this->money($this->total) }}</strong>
                </div>

                <div class="bw-pos-discount-trigger-row">
                    @php
                        $tipFullWidth = $this->descuentoMonto <= 0 && ! $this->canSplitOrder;
                        $splitFullWidth = $this->descuentoMonto > 0 && $this->canSplitOrder;
                    @endphp
                    <button type="button" wire:click="togglePropina" wire:loading.attr="disabled" class="bw-pos-email-btn {{ $this->propinaActiva ? 'is-clear' : '' }} {{ $tipFullWidth ? 'is-full' : '' }}">
                        <span>{{ $this->propinaActiva ? 'Quitar propina ('.rtrim(rtrim(number_format($pedido->propinaPorcentaje(), 2, '.', ''), '0'), '.').'%)' : '+ Propina ('.rtrim(rtrim(number_format((float) config('pos.propina_porcentaje_default', 10), 2, '.', ''), '0'), '.').'%)' }}</span>
                    </button>
                    <button type="button" wire:click="printPreCuenta" wire:loading.attr="disabled" class="bw-pos-email-btn">
                        <x-heroicon-o-document-text class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span>Pre-cuenta</span>
                    </button>
                    <button type="button" wire:click="abrirModalDescuento" class="bw-pos-email-btn">
                        <x-heroicon-o-tag class="h-4 w-4 shrink-0" aria-hidden="true" />
                        <span>{{ $this->descuentoMonto > 0 ? 'Editar descuento' : 'Descuento (Admin)' }}</span>
                    </button>
                    @if ($this->descuentoMonto > 0)
                        <button type="button" wire:click="quitarDescuento" class="bw-pos-email-btn is-clear">
                            Quitar
                        </button>
                    @endif
                    @if ($this->canSplitOrder)
                        <button type="button" wire:click="abrirModalSeparar" class="bw-pos-email-btn {{ $splitFullWidth ? 'is-full' : '' }}">
                            <x-heroicon-o-arrows-right-left class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span>Separar cuenta</span>
                        </button>
                    @endif
                </div>

                @if ($preCuentaFeedback)
                    <div class="bw-pos-feedback is-success" role="status">
                        <span>{{ $preCuentaFeedback }}</span>
                        @if ($lastSplitPedidoId)
                            <a href="{{ \App\Filament\Pages\Pos\ChargeOrder::getUrl(['pedido' => $lastSplitPedidoId]) }}" class="underline font-bold ml-1">
                                Cobrar #{{ $lastSplitPedidoCodigo }} →
                            </a>
                        @endif
                    </div>
                @endif

                @if ($feedback)
                    <div class="bw-pos-feedback is-error" role="alert">{{ $feedback }}</div>
                @endif

                <fieldset class="bw-pos-payment-methods">
                    <legend id="payment-title">Método de pago</legend>
                    @foreach (\App\Enums\MetodoPago::cases() as $method)
                        <label class="bw-pos-payment-method {{ $metodoPago === $method->value ? 'is-selected' : '' }}">
                            <input type="radio" wire:model.live="metodoPago" value="{{ $method->value }}">
                            <span>
                                @if ($method === \App\Enums\MetodoPago::EFECTIVO)
                                    <x-heroicon-o-banknotes class="h-5 w-5" />
                                @else
                                    <x-heroicon-o-credit-card class="h-5 w-5" />
                                @endif
                                {{ $method->label() }}
                            </span>
                        </label>
                    @endforeach
                </fieldset>

                @if ($metodoPago === \App\Enums\MetodoPago::EFECTIVO->value)
                    <div class="bw-pos-cash-flow">
                        <div class="bw-pos-payment-field">
                            <span>Monto recibido</span>
                            <div class="bw-pos-amount-display">
                                <span>{{ $this->simboloMoneda }}</span>
                                <strong>{{ $montoRecibido === '' ? '0.00' : $montoRecibido }}</strong>
                            </div>
                        </div>

                        <div class="bw-pos-quick-amounts" aria-label="Montos rápidos">
                            @foreach ($this->montosRapidos as $monto)
                                <button type="button" wire:click="usarMontoRapido('{{ $monto }}')" class="bw-pos-quick-amount">
                                    {{ $this->simboloMoneda }}{{ number_format((float) $monto, 2) }}
                                </button>
                            @endforeach
                            <button type="button" wire:click="usarMontoExacto" class="bw-pos-quick-amount is-exacto">
                                Exacto
                            </button>
                        </div>

                        <button type="button" @click="manualOpen = true; $wire.limpiarMonto()" class="bw-pos-quick-amount is-manual">
                            <x-heroicon-o-pencil-square class="h-5 w-5" /> Manual
                        </button>

                        <div class="bw-pos-change-row">
                            <span>Cambio</span>
                            <strong>{{ $this->money($this->change) }}</strong>
                        </div>
                    </div>
                @else
                    <div class="bw-pos-card-note">
                        <x-heroicon-o-information-circle class="h-5 w-5" />
                        <span>Se cobrará el total exacto con tarjeta.</span>
                    </div>

                    <label class="bw-pos-toggle {{ $tarjetaAprobada ? 'is-on' : '' }}">
                        <input type="checkbox" wire:model.live="tarjetaAprobada">
                        <span class="bw-pos-toggle-track" aria-hidden="true"></span>
                        <span>El datáfono aprobó el pago</span>
                    </label>
                @endif

                <button type="button" wire:click="charge" class="bw-pos-charge-button" @disabled(! $this->canSubmitPayment)>
                    <x-heroicon-o-check-circle class="h-5 w-5" />
                    Cobrar {{ $this->money($this->total) }}
                </button>

                <a href="{{ $this->backUrl() }}" class="bw-pos-secondary-button bw-pos-charge-back">
                    {{ $pedido->origen_pedido?->value === \App\Enums\OrigenPedido::DISPOSITIVO->value ? 'Volver a pendientes' : 'Volver al pedido' }}
                </a>
            </aside>
        </main>

        <!-- MODAL TECLADO NUMÉRICO EFECTIVO -->
        <div x-show="manualOpen" x-cloak x-trap.noscroll="manualOpen" class="bw-pos-combo-modal" role="dialog" aria-modal="true" aria-labelledby="manual-amount-modal-title">
            <button type="button" class="bw-pos-combo-backdrop" @click="manualOpen = false" aria-label="Cerrar"></button>
            <section class="bw-pos-numpad-dialog">
                <header class="bw-pos-numpad-dialog-header">
                    <div>
                        <span class="bw-pos-step-label">MONTO RECIBIDO EN EFECTIVO</span>
                        <h2 id="manual-amount-modal-title">Ingresar Efectivo</h2>
                        <p>Total a cobrar: <strong>{{ $this->money($this->total) }}</strong></p>
                    </div>
                    <button type="button" @click="manualOpen = false" class="bw-pos-dialog-close" aria-label="Cerrar">
                        <x-heroicon-o-x-mark class="h-6 w-6" />
                    </button>
                </header>

                <div class="bw-pos-numpad-display-box">
                    <span class="bw-pos-numpad-prefix">{{ $this->simboloMoneda }}</span>
                    <span class="bw-pos-numpad-value">{{ $montoRecibido === '' ? '0.00' : number_format((float) $montoRecibido, 2, '.', '') }}</span>
                </div>

                @if ($feedback)
                    <div class="bw-pos-feedback is-error" role="alert">{{ $feedback }}</div>
                @endif
                <div class="bw-pos-change-row"><span>Cambio</span><strong>{{ $this->money($this->change) }}</strong></div>

                <div class="bw-pos-numpad-grid">
                    @foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9'] as $d)
                        <button type="button" wire:click="ingresarDigito('{{ $d }}')" class="bw-pos-numpad-key">{{ $d }}</button>
                    @endforeach
                    <button type="button" wire:click="ingresarDigito('.')" class="bw-pos-numpad-key font-bold">.</button>
                    <button type="button" wire:click="ingresarDigito('0')" class="bw-pos-numpad-key">0</button>
                    <button type="button" wire:click="borrarDigito" class="bw-pos-numpad-key is-backspace"><x-heroicon-o-backspace class="h-5 w-5" aria-hidden="true" /></button>
                </div>

                <footer class="bw-pos-numpad-dialog-footer">
                    <button type="button" wire:click="limpiarMonto" class="bw-pos-secondary-button">Limpiar</button>
                    <button type="button" wire:click="charge" class="bw-pos-primary-button" @disabled($montoRecibido === '' || (float) $montoRecibido < $this->total)>
                        <x-heroicon-o-check class="h-5 w-5" />
                        <span>Cobrar Monto</span>
                    </button>
                </footer>
            </section>
        </div>

        <!-- MODAL TECLADO TÁCTIL DE CORREO -->
        <div x-show="emailPadOpen" x-cloak x-trap.noscroll="emailPadOpen" class="bw-pos-combo-modal" role="dialog" aria-modal="true" aria-labelledby="email-pad-title">
            <button type="button" class="bw-pos-combo-backdrop" @click="emailPadOpen = false" aria-label="Cerrar"></button>
            <section class="bw-pos-numpad-dialog bw-pos-customer-dialog">
                <header class="bw-pos-numpad-dialog-header">
                    <div>
                        <span class="bw-pos-step-label">CORREO DEL CLIENTE (OPCIONAL)</span>
                        <h2 id="email-pad-title">Ingresar correo electrónico</h2>
                        <p>Entre 6 y 100 caracteres, o deja vacío para entregar por QR.</p>
                    </div>
                    <button type="button" @click="emailPadOpen = false" class="bw-pos-dialog-close" aria-label="Cerrar">
                        <x-heroicon-o-x-mark class="h-6 w-6" />
                    </button>
                </header>

                <label class="bw-pos-customer-input-wrap">
                    <x-heroicon-o-envelope class="h-5 w-5" aria-hidden="true" />
                    <input
                        type="email"
                        x-model="emailDraft"
                        maxlength="100"
                        placeholder="cliente@correo.com"
                        class="bw-pos-customer-input"
                        autocomplete="off"
                        x-ref="emailPadInput"
                        @keydown.enter.prevent="applyEmailPad()"
                        x-effect="if (emailPadOpen) { $refs.emailPadInput.focus() }"
                    >
                </label>

                <div class="bw-pos-keyboard" aria-label="Teclado táctil para correo electrónico">
                    @foreach ([
                        ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'],
                        ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'],
                        ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', '@'],
                        ['z', 'x', 'c', 'v', 'b', 'n', 'm', '.', '_', '-'],
                    ] as $row)
                        <div class="bw-pos-keyboard-row">
                            @foreach ($row as $key)
                                <button type="button" class="bw-pos-keyboard-key" @click="appendEmail('{{ $key }}')">{{ $key }}</button>
                            @endforeach
                        </div>
                    @endforeach
                    <div class="bw-pos-keyboard-row">
                        <button type="button" class="bw-pos-keyboard-key is-accent" @click="appendEmail('@gmail.com')">@gmail.com</button>
                        <button type="button" class="bw-pos-keyboard-key is-accent" @click="appendEmail('@hotmail.com')">@hotmail.com</button>
                        <button type="button" class="bw-pos-keyboard-key is-accent" @click="appendEmail('.com')">.com</button>
                        <button type="button" class="bw-pos-keyboard-key is-backspace" @click="backspaceEmail()" aria-label="Borrar último carácter">
                            <x-heroicon-o-backspace class="h-5 w-5" aria-hidden="true" />
                        </button>
                        <button type="button" class="bw-pos-keyboard-key is-clear" @click="emailDraft = ''">Sin correo</button>
                    </div>
                </div>

                <footer class="bw-pos-numpad-dialog-footer bw-pos-customer-footer">
                    <button type="button" @click="emailPadOpen = false" class="bw-pos-secondary-button">Cancelar</button>
                    <button type="button" @click="applyEmailPad()" class="bw-pos-primary-button">
                        <x-heroicon-o-check class="h-5 w-5" />
                        <span>Aplicar correo</span>
                    </button>
                </footer>
            </section>
        </div>

        <!-- MODAL CAPTURA / EDICIÓN DE CONTRIBUYENTE CCF (DTE-03) -->
        @if ($ccfModalOpen)
            <div class="bw-pos-combo-modal" role="dialog" aria-modal="true" aria-labelledby="ccf-modal-title">
                <button type="button" class="bw-pos-combo-backdrop" wire:click="cerrarModalCcf" aria-label="Cerrar"></button>
                <section class="bw-pos-combo-dialog bw-pos-ccf-dialog">
                    <header class="bw-pos-combo-dialog-header">
                        <div>
                            <span class="bw-pos-step-label">CRÉDITO FISCAL (DTE-03)</span>
                            <h2 id="ccf-modal-title">Datos del contribuyente</h2>
                            <p>Todos los campos con * son obligatorios por esquema MH (incluyendo distrito).</p>
                        </div>
                        <button type="button" wire:click="cerrarModalCcf" class="bw-pos-dialog-close" aria-label="Cerrar">
                            <x-heroicon-o-x-mark class="h-5 w-5" />
                        </button>
                    </header>

                    <div class="bw-pos-ccf-dialog-body">
                        @if ($ccfModalError)
                            <div class="bw-pos-feedback is-error" role="alert">{{ $ccfModalError }}</div>
                        @endif

                        @if ($ccfModalAviso)
                            <div class="bw-pos-feedback is-warning" role="status">{{ $ccfModalAviso }}</div>
                        @endif

                        <div class="bw-pos-ccf-form-grid">
                            <label class="bw-pos-ccf-field">
                                <span>NIT *</span>
                                <input type="text" wire:model="ccf.nit" maxlength="18" placeholder="06141203181110" class="bw-pos-compact-input">
                            </label>
                            <label class="bw-pos-ccf-field">
                                <span>NRC *</span>
                                <input type="text" wire:model="ccf.nrc" maxlength="10" placeholder="1234567" class="bw-pos-compact-input">
                            </label>
                            <label class="bw-pos-ccf-field is-span-2">
                                <span>Nombre o razón social *</span>
                                <input type="text" wire:model="ccf.nombre" maxlength="200" placeholder="Empresa S.A. de C.V." class="bw-pos-compact-input">
                            </label>
                            <label class="bw-pos-ccf-field is-span-2">
                                <span>Nombre comercial</span>
                                <input type="text" wire:model="ccf.nombreComercial" maxlength="150" placeholder="Opcional" class="bw-pos-compact-input">
                            </label>
                            <div class="bw-pos-ccf-field is-span-2">
                                <span>Cód. actividad (CAT-019) *</span>

                                @if ($this->actividadCcfSeleccionada)
                                    <div class="bw-pos-ccf-selected">
                                        <div class="bw-pos-ccf-selected-info">
                                            <strong>{{ $this->actividadCcfSeleccionada['codigo'] }} — {{ $this->actividadCcfSeleccionada['nombre'] }}</strong>
                                            <span>{{ $this->catalogoActividadVersion }}</span>
                                        </div>
                                        <div class="bw-pos-ccf-selected-actions">
                                            @if ($this->actividadCcfDescripcionDistinta)
                                                <button type="button" wire:click="aplicarDescripcionOficialActividad" class="bw-pos-email-btn is-primary">Aplicar descripción oficial</button>
                                            @endif
                                            <button type="button" wire:click="abrirBuscadorActividad" class="bw-pos-email-btn">Cambiar</button>
                                        </div>
                                    </div>
                                @else
                                    <p class="bw-pos-fiscal-hint">
                                        Selecciona una actividad económica del catálogo MH CAT-019; no se aceptan códigos ni descripciones libres.
                                    </p>
                                @endif

                                @if ($mostrarBuscadorActividad || ! $this->actividadCcfSeleccionada)
                                    <div class="bw-pos-ccf-search-row">
                                        <div class="bw-pos-email-input-wrap">
                                            <x-heroicon-o-magnifying-glass class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            <input
                                                type="search"
                                                wire:model.live.debounce.200ms="busquedaActividad"
                                                placeholder="Buscar por código o descripción (sin distinguir mayúsculas ni acentos)..."
                                                class="bw-pos-email-input"
                                                aria-label="Buscar actividad económica CAT-019"
                                                aria-describedby="ccf-actividad-ayuda"
                                                role="combobox"
                                                aria-autocomplete="list"
                                                aria-haspopup="listbox"
                                                aria-controls="ccf-actividad-options"
                                                aria-expanded="{{ $mostrarResultadosActividad ? 'true' : 'false' }}"
                                                aria-activedescendant="{{ $mostrarResultadosActividad && $indiceActividadActivo >= 0 ? 'ccf-actividad-option-'.$indiceActividadActivo : '' }}"
                                                wire:keydown.arrow-down.prevent="moverIndiceActividad(1)"
                                                wire:keydown.arrow-up.prevent="moverIndiceActividad(-1)"
                                                wire:keydown.enter.prevent="seleccionarActividadActiva"
                                                wire:keydown.escape.prevent="cerrarPopupActividad"
                                            >
                                        </div>
                                        @if ($this->actividadCcfSeleccionada)
                                            <button type="button" wire:click="cerrarBuscadorActividad" class="bw-pos-email-btn">Cancelar</button>
                                        @endif
                                    </div>
                                    <p id="ccf-actividad-ayuda" class="bw-pos-fiscal-hint">
                                        Usa ↑ y ↓ para recorrer resultados, Enter para seleccionar y Escape para cerrar la lista.
                                    </p>

                                    <div id="ccf-actividad-options" class="bw-pos-ccf-results" role="listbox" aria-label="Resultados del catálogo CAT-019" @if (! $mostrarResultadosActividad) hidden @endif>
                                        @if ($mostrarResultadosActividad)
                                            @if ($this->actividadesCcf !== [])
                                                @foreach ($this->actividadesCcf as $actividad)
                                                    <button
                                                        type="button"
                                                        wire:key="actividad-{{ $actividad['codigo'] }}"
                                                        wire:click="seleccionarActividad('{{ $actividad['codigo'] }}')"
                                                        id="ccf-actividad-option-{{ $loop->index }}"
                                                        role="option"
                                                        tabindex="-1"
                                                        aria-selected="{{ $indiceActividadActivo === $loop->index ? 'true' : 'false' }}"
                                                        class="bw-pos-ccf-result-item {{ $indiceActividadActivo === $loop->index ? 'is-active' : '' }}"
                                                    >
                                                        <strong>{{ $actividad['codigo'] }}</strong>
                                                        <span>{{ $actividad['nombre'] }}</span>
                                                    </button>
                                                @endforeach
                                            @else
                                                <div class="bw-pos-ccf-result-empty" role="option" aria-disabled="true" aria-selected="false">
                                                    No hay actividades que coincidan con la búsqueda.
                                                </div>
                                            @endif
                                        @endif
                                    </div>

                                    @if ($mostrarResultadosActividad && $this->actividadesCcfTruncadas)
                                        <p class="bw-pos-fiscal-hint">
                                            Mostrando {{ count($this->actividadesCcf) }} de {{ $this->actividadesCcfTotal }} coincidencias. Refina la búsqueda por código o descripción.
                                        </p>
                                    @endif
                                @endif

                                <p class="bw-pos-ccf-catalog-note">
                                    {{ $this->catalogoActividadVersion }} · Seleccionar una actividad confirma que código y descripción pertenecen a CAT-019; no confirma que corresponda al NRC del receptor.
                                </p>
                            </div>
                            <label class="bw-pos-ccf-field">
                                <span>Departamento *</span>
                                <select wire:model.live="ccf.departamento" class="bw-pos-compact-input">
                                    <option value="">Selecciona…</option>
                                    @foreach ($this->departamentosCcf as $opcion)
                                        <option value="{{ $opcion['codigo'] }}">{{ $opcion['etiqueta'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="bw-pos-ccf-field">
                                <span>Municipio *</span>
                                <select wire:model.live="ccf.municipio" class="bw-pos-compact-input" @disabled($this->municipiosCcf === [])>
                                    <option value="">{{ $this->municipiosCcf === [] ? 'Selecciona departamento' : 'Selecciona…' }}</option>
                                    @foreach ($this->municipiosCcf as $opcion)
                                        <option value="{{ $opcion['codigo'] }}">{{ $opcion['etiqueta'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="bw-pos-ccf-field">
                                <span>Distrito *</span>
                                <select wire:model.live="ccf.distrito" class="bw-pos-compact-input" @disabled($this->distritosCcf === [])>
                                    <option value="">{{ $this->distritosCcf === [] ? 'Selecciona municipio' : 'Selecciona…' }}</option>
                                    @foreach ($this->distritosCcf as $opcion)
                                        <option value="{{ $opcion['codigo'] }}">{{ $opcion['etiqueta'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="bw-pos-ccf-field">
                                <span>Teléfono</span>
                                <input type="text" wire:model="ccf.telefono" maxlength="30" placeholder="Opcional" class="bw-pos-compact-input">
                            </label>
                            <label class="bw-pos-ccf-field is-span-2">
                                <span>Dirección (complemento) *</span>
                                <input type="text" wire:model="ccf.direccion" maxlength="200" placeholder="Dirección fiscal completa" class="bw-pos-compact-input">
                            </label>
                            <label class="bw-pos-ccf-field is-span-2">
                                <span>Correo electrónico (opcional · 6–100)</span>
                                <input type="email" wire:model="ccf.correo" maxlength="100" placeholder="facturas@empresa.com" class="bw-pos-compact-input">
                            </label>
                        </div>

                        <p class="bw-pos-ccf-catalog-note">{{ $this->catalogoGeoVersion }} · Solo receptores nacionales: el código 00 (extranjeros) no está disponible en CCF.</p>

                        <label class="bw-pos-ccf-save-toggle">
                            <input type="checkbox" wire:model="guardarContribuyenteFrecuente">
                            <span>Guardar en contribuyentes frecuentes de este establecimiento</span>
                        </label>
                    </div>

                    <footer class="bw-pos-combo-dialog-footer">
                        <button type="button" wire:click="cerrarModalCcf" class="bw-pos-secondary-button">Cancelar</button>
                        <button type="button" wire:click="guardarDatosCcf" class="bw-pos-primary-button">
                            <x-heroicon-o-check class="h-5 w-5" />
                            <span>Usar datos CCF</span>
                        </button>
                    </footer>
                </section>
            </div>
        @endif

        <!-- MODAL DESCUENTO A TODO EL PEDIDO -->
        @if ($descuentoModalOpen)
            <div class="bw-pos-combo-modal" role="dialog" aria-modal="true" aria-labelledby="discount-modal-title">
                <button type="button" class="bw-pos-combo-backdrop" wire:click="cerrarModalDescuento" aria-label="Cerrar"></button>
                <section class="bw-pos-numpad-dialog bw-pos-customer-dialog">
                    <header class="bw-pos-numpad-dialog-header">
                        <div>
                            <span class="bw-pos-step-label">DESCUENTO AL PEDIDO</span>
                            <h2 id="discount-modal-title">Aplicar descuento</h2>
                            <p>Subtotal actual: <strong>{{ $this->money($this->subtotal) }}</strong> · Se reflejará en el comprobante y en Hacienda.</p>
                        </div>
                        <button type="button" wire:click="cerrarModalDescuento" class="bw-pos-dialog-close" aria-label="Cerrar">
                            <x-heroicon-o-x-mark class="h-6 w-6" />
                        </button>
                    </header>

                    @if ($descuentoModalError)
                        <div class="bw-pos-feedback is-error" role="alert">{{ $descuentoModalError }}</div>
                    @endif

                    <div class="bw-pos-dte-toggle" style="margin-top: 10px;" role="radiogroup" aria-label="Tipo de descuento">
                        <button type="button" wire:click="$set('descuentoTipo', 'PORCENTAJE')" class="bw-pos-dte-option {{ $descuentoTipo === 'PORCENTAJE' ? 'is-selected' : '' }}">
                            Porcentaje (%)
                        </button>
                        <button type="button" wire:click="$set('descuentoTipo', 'MONTO')" class="bw-pos-dte-option {{ $descuentoTipo === 'MONTO' ? 'is-selected' : '' }}">
                            Monto fijo ({{ $this->simboloMoneda }})
                        </button>
                    </div>

                    @if ($descuentoTipo === 'PORCENTAJE')
                        <div class="bw-pos-quick-reasons" aria-label="Porcentajes rápidos">
                            @foreach (['5', '10', '15', '20', '25', '50'] as $pct)
                                <button type="button" wire:click="elegirPorcentajeRapido('{{ $pct }}')" class="bw-pos-email-btn {{ $descuentoValor === $pct ? 'is-primary' : '' }}">
                                    {{ $pct }}%
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div class="bw-pos-ccf-form-grid">
                        <label class="bw-pos-ccf-field">
                            <span>{{ $descuentoTipo === 'PORCENTAJE' ? 'Porcentaje (%)' : 'Monto (' . $this->simboloMoneda . ')' }} *</span>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                max="{{ $descuentoTipo === 'PORCENTAJE' ? '100' : $this->subtotal }}"
                                wire:model="descuentoValor"
                                placeholder="{{ $descuentoTipo === 'PORCENTAJE' ? 'Ej: 20' : 'Ej: 5.00' }}"
                                class="bw-pos-compact-input"
                            >
                        </label>
                        <label class="bw-pos-ccf-field">
                            <span>Motivo obligatorio *</span>
                            <input
                                type="text"
                                wire:model="descuentoMotivo"
                                maxlength="150"
                                placeholder="Ej: Autorizado por jefe"
                                class="bw-pos-compact-input"
                            >
                        </label>
                    </div>

                    <div class="bw-pos-quick-reasons" aria-label="Motivos rápidos de descuento">
                        @foreach (['Autorizado por jefe', 'Cortesía familiar', 'Cliente frecuente', 'Promoción del día'] as $motivoChip)
                            <button type="button" wire:click="elegirMotivoDescuento('{{ $motivoChip }}')" class="bw-pos-email-btn {{ $descuentoMotivo === $motivoChip ? 'is-primary' : '' }}">
                                {{ $motivoChip }}
                            </button>
                        @endforeach
                    </div>

                    @if (! $this->canApplyDiscountDirectly)
                        <div class="bw-pos-admin-pin-box">
                            <p class="bw-pos-admin-pin-title">Autorización de administrador (obligatoria)</p>
                            <div class="bw-pos-ccf-form-grid" style="margin-top: 6px;">
                                <label class="bw-pos-ccf-field">
                                    <span>Usuario / código admin *</span>
                                    <input type="text" wire:model="descuentoAdminUser" placeholder="Ej: admin" class="bw-pos-compact-input" autocomplete="off">
                                </label>
                                <label class="bw-pos-ccf-field">
                                    <span>PIN / contraseña admin *</span>
                                    <input type="password" wire:model="descuentoAdminPin" placeholder="••••" class="bw-pos-compact-input" autocomplete="new-password">
                                </label>
                            </div>
                        </div>
                    @endif

                    <footer class="bw-pos-numpad-dialog-footer bw-pos-customer-footer">
                        <button type="button" wire:click="cerrarModalDescuento" class="bw-pos-secondary-button">Cancelar</button>
                        @if ($this->descuentoMonto > 0)
                            <button type="button" wire:click="quitarDescuento" class="bw-pos-email-btn is-clear">Quitar descuento</button>
                        @endif
                        <button type="button" wire:click="aplicarDescuento" class="bw-pos-primary-button">
                            <x-heroicon-o-check class="h-5 w-5" />
                            <span>Aplicar descuento</span>
                        </button>
                    </footer>
                </section>
            </div>
        @endif

        @if ($splitModalOpen)
            <div class="bw-pos-combo-modal" role="dialog" aria-modal="true" aria-labelledby="split-modal-title">
                <button type="button" class="bw-pos-combo-backdrop" wire:click="cerrarModalSeparar" aria-label="Cerrar"></button>
                <section class="bw-pos-numpad-dialog bw-pos-ccf-dialog">
                    <header class="bw-pos-numpad-dialog-header">
                        <div>
                            <span class="bw-pos-step-label">SEPARAR CUENTA · SIN REENVIAR A COCINA</span>
                            <h2 id="split-modal-title">Elegir productos para la nueva cuenta</h2>
                        </div>
                        <button type="button" wire:click="cerrarModalSeparar" class="bw-pos-dialog-close" aria-label="Cerrar">
                            <x-heroicon-o-x-mark class="h-6 w-6" />
                        </button>
                    </header>

                    @if ($splitModalError)
                        <div class="bw-pos-feedback is-error" role="alert">{{ $splitModalError }}</div>
                    @endif

                    <div class="bw-pos-split-list">
                        @foreach ($this->activeDetails as $line)
                            @php
                                $lineId = (int) $line->getKey();
                                $selectedQty = (int) ($splitQuantities[$lineId] ?? 0);
                                $maxQty = (int) $line->cantidad;
                            @endphp
                            <div class="bw-pos-split-row {{ $selectedQty > 0 ? 'is-selected' : '' }}">
                                <div class="bw-pos-split-item">
                                    <strong>{{ $line->combo?->nombre ?? $line->producto?->nombre }}</strong>
                                    <small>{{ $this->money((float) $line->precio_unitario) }} c/u · Disp: {{ $maxQty }}</small>
                                </div>
                                <div class="bw-pos-split-controls">
                                    <button type="button" wire:click="decrementarSplit({{ $lineId }})" class="bw-pos-split-step" @disabled($selectedQty <= 0) aria-label="Quitar uno">−</button>
                                    <span class="bw-pos-split-qty">{{ $selectedQty }} / {{ $maxQty }}</span>
                                    <button type="button" wire:click="incrementarSplit({{ $lineId }})" class="bw-pos-split-step" @disabled($selectedQty >= $maxQty) aria-label="Agregar uno">+</button>
                                    <button type="button" wire:click="alternarLineaSplit({{ $lineId }})" class="bw-pos-email-btn {{ $selectedQty === $maxQty ? 'is-primary' : '' }}">
                                        {{ $selectedQty === $maxQty ? 'Quitar' : 'Todo' }}
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <label class="bw-pos-ccf-field" style="margin-top: 8px;">
                        <span>Nombre del cliente de la nueva cuenta (opcional)</span>
                        <input
                            type="text"
                            wire:model="splitClienteNombre"
                            maxlength="60"
                            placeholder="Ej: Ana López"
                            class="bw-pos-compact-input"
                        >
                    </label>

                    <div class="bw-pos-split-summary">
                        <div>
                            <span>Nueva cuenta ({{ $this->splitSelectedUnits }} prod.)</span>
                            <strong>{{ $this->money($this->splitSubtotal) }}</strong>
                        </div>
                        <div>
                            <span>Queda en esta cuenta ({{ max(0, $this->splitTotalUnits - $this->splitSelectedUnits) }} prod.)</span>
                            <strong>{{ $this->money(max(0, round($this->subtotal - $this->splitSubtotal, 2))) }}</strong>
                        </div>
                    </div>

                    <footer class="bw-pos-numpad-dialog-footer bw-pos-customer-footer">
                        <button type="button" wire:click="cerrarModalSeparar" class="bw-pos-secondary-button">Cancelar</button>
                        <button
                            type="button"
                            wire:click="confirmarSeparar(false)"
                            class="bw-pos-email-btn"
                            @disabled($this->splitSelectedUnits < 1 || $this->splitSelectedUnits >= $this->splitTotalUnits)
                        >
                            Solo separar
                        </button>
                        <button
                            type="button"
                            wire:click="confirmarSeparar(true)"
                            class="bw-pos-primary-button"
                            @disabled($this->splitSelectedUnits < 1 || $this->splitSelectedUnits >= $this->splitTotalUnits)
                        >
                            <x-heroicon-o-check class="h-5 w-5" />
                            <span>Separar y cobrar nueva</span>
                        </button>
                    </footer>
                </section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
