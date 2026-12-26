<?php

namespace App\Filament\Pages\Pos;

use App\Application\Printing\QueuePreCuentaTicket;
use App\Application\Printing\QueueTicketResult;
use App\Enums\DisponibilidadProducto;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoImpresion;
use App\Enums\EstadoLineaPedido;
use App\Enums\FlujoUbicacionMesa;
use App\Enums\MasaPupusa;
use App\Enums\MetodoPago;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use App\Models\Categoria;
use App\Models\Combo;
use App\Models\DetallePedido;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\UbicacionMesa;
use App\Services\AdminAuthorizationService;
use App\Services\CobroService;
use App\Services\ConfiguracionService;
use App\Services\Orders\OrderLinePresenter;
use App\Services\PedidoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

class OrderEntry extends PosPage
{
    private const RESERVED_COMBO_CATEGORY_NAME = 'combos';

    protected static ?string $slug = 'pos/orden/{pedido}';

    protected static ?string $title = 'Punto de Venta';

    protected string $view = 'filament.admin.pages.pos.order-entry';

    public Pedido $pedido;

    public string $search = '';

    public string $category = 'all';

    public ?string $selectedGroup = null;

    public ?string $feedback = null;

    public string $nombreCliente = '';

    public string $correoCliente = '';

    public string $recallCode = '';

    public bool $recallModalOpen = false;

    public string $recallInput = '';

    public bool $manualAmountModalOpen = false;

    public bool $changeModalOpen = false;

    public float $lastTotal = 0.0;

    public float $lastReceived = 0.0;

    public float $lastChange = 0.0;

    public string $lastCode = '';

    public ?int $lastNewPedidoId = null;

    public string $metodoPago = MetodoPago::EFECTIVO->value;

    public string $montoRecibido = '';

    public bool $tarjetaAprobada = false;

    public bool $comboModalOpen = false;

    public ?int $selectedComboId = null;

    public ?int $editingComboLineId = null;

    public array $comboSelections = [];

    public bool $masaModalOpen = false;

    public ?int $selectedMasaProductId = null;

    public ?int $editingMasaLineId = null;

    public string $selectedMasa = '';

    public bool $noteModalOpen = false;

    public string $noteScope = 'line';

    public ?int $noteTargetLineId = null;

    public string $noteTargetTitle = '';

    public string $noteDraft = '';

    public ?string $noteError = null;

    public string $comboMasa = '';

    public bool $mesaModalOpen = false;

    public string $mesaZona = '';

    public bool $sentLineModalOpen = false;

    public ?int $sentLineTargetId = null;

    public string $sentLineTargetName = '';

    public int $sentLineRemoveQty = 1;

    public string $sentLineReason = '';

    public string $sentLineAdminUser = '';

    public string $sentLineAdminPin = '';

    public ?string $sentLineError = null;

    public bool $priceModalOpen = false;

    public ?int $priceTargetLineId = null;

    public string $priceTargetName = '';

    public string $priceCurrentValue = '';

    public string $priceNewValue = '';

    public string $priceReason = '';

    public string $priceAdminUser = '';

    public string $priceAdminPin = '';

    public ?string $priceError = null;

    public function mount(Pedido $pedido): void
    {
        $establishmentId = $this->establishmentOrNull()?->getKey();

        if ($establishmentId !== null && (int) $pedido->establecimiento_id !== (int) $establishmentId) {
            abort(404);
        }

        if (! $this->ensureCashSession()) {
            return;
        }

        if (! $pedido->isOpen()) {
            $this->pedido = $pedido;
            session()->flash('pos_feedback', match ($pedido->estado_comercial) {
                EstadoComercialPedido::CANCELADO => 'La orden fue cancelada y ya no está disponible para edición.',
                EstadoComercialPedido::CERRADO => 'La orden ya fue cerrada y no está disponible para edición.',
                default => 'La orden ya no está disponible para edición.',
            });
            $this->redirect(ListaPedidos::getUrl());

            return;
        }

        $this->pedido = $pedido;
        $this->nombreCliente = (string) ($pedido->nombre_cliente ?? '');
        $this->correoCliente = (string) ($pedido->correo_cliente ?? '');
        $this->refreshPedido();

        $feedback = session('pos_feedback');
        if ($feedback) {
            $this->feedback = $feedback;
        }
    }

    public function selectCategory(string $category): void
    {
        // No hay pestaña "Todo": al tocar de nuevo la categoría activa se
        // vuelve al catálogo completo sin dejar ninguna pestaña marcada.
        $this->category = $this->category === $category ? 'all' : $category;
    }

    public function selectGroup(?string $groupId): void
    {
        $this->selectedGroup = $groupId;
        $this->category = 'all';
    }

    public function backToGroups(): void
    {
        $this->selectedGroup = null;
        $this->category = 'all';
    }

    public function discardEmptyAndBack(): void
    {
        try {
            app(PedidoService::class)->discardEmptyDraft($this->pedido, auth()->user());
            $this->redirect(ServiceSelection::getUrl());
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function startFreshOrder(): void
    {
        try {
            $pedido = app(PedidoService::class)->startOrder(
                TipoPedido::PARA_LLEVAR,
                auth()->user(),
                null,
                OrigenPedido::CAJA,
            );

            $this->redirect(self::getUrl(['pedido' => $pedido->getKey()]));
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo iniciar el pedido.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function saveCustomerName(?string $nombreCliente = null): void
    {
        try {
            $this->pedido = app(PedidoService::class)->setCustomerName(
                $this->pedido,
                $nombreCliente ?? $this->nombreCliente,
                auth()->user(),
            );

            $this->nombreCliente = (string) ($this->pedido->nombre_cliente ?? '');
            $this->refreshPedido();
            $this->feedback = $this->nombreCliente !== ''
                ? 'Cliente actualizado.'
                : 'Se quitó el nombre del cliente.';
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo guardar el cliente.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function saveCustomer(?string $nombreCliente = null, ?string $correoCliente = null): bool
    {
        try {
            $service = app(PedidoService::class);
            $actor = auth()->user();

            $this->pedido = $service->setCustomerEmail(
                $this->pedido,
                $correoCliente ?? $this->correoCliente,
                $actor,
            );

            $this->pedido = $service->setCustomerName(
                $this->pedido,
                $nombreCliente ?? $this->nombreCliente,
                $actor,
            );

            $this->nombreCliente = (string) ($this->pedido->nombre_cliente ?? '');
            $this->correoCliente = (string) ($this->pedido->correo_cliente ?? '');
            $this->refreshPedido();

            $this->feedback = ($this->nombreCliente !== '' || $this->correoCliente !== '')
                ? 'Datos del cliente actualizados.'
                : 'Se limpiaron los datos del cliente.';

            return true;
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudieron guardar los datos del cliente.';

            return false;
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();

            return false;
        }
    }

    public function goToChargeCheckout(): void
    {
        if (! $this->canCharge) {
            $this->feedback = 'Agrega al menos un producto antes de pasar a cobro.';

            return;
        }

        $this->redirect(ChargeOrder::getUrl(['pedido' => $this->pedido->getKey()]));
    }

    public function recallOrder(): void
    {
        $code = trim($this->recallCode, " #\t\n\r\0\x0B");

        if ($code === '') {
            return;
        }

        $establishmentId = $this->establishment()->getKey();

        $query = Pedido::query()
            ->where('establecimiento_id', $establishmentId)
            ->whereIn('estado_comercial', [
                EstadoComercialPedido::ABIERTO->value,
                EstadoComercialPedido::PENDIENTE_COBRO->value,
            ])
            ->whereHas('detalles', fn ($details) => $details->where('estado_linea', EstadoLineaPedido::ACTIVA->value));

        $found = null;

        if (is_numeric($code)) {
            $num = (int) $code;
            $found = (clone $query)->where('codigo_corto', $num)->latest('id')->first()
                ?? (clone $query)->whereHas('mesa', fn ($q) => $q->where('numero', $num))->latest('id')->first();
        }

        if (! $found) {
            $found = (clone $query)->where('numero_seguimiento', 'LIKE', "%{$code}%")->latest('id')->first();
        }

        if ($found) {
            $this->recallCode = '';
            $this->redirect(self::getUrl(['pedido' => $found->getKey()]));

            return;
        }

        $this->feedback = "No se encontró ningún pedido pendiente con '{$this->recallCode}'.";
    }

    public function openRecallModal(): void
    {
        $this->recallInput = '';
        $this->recallModalOpen = true;
    }

    public function closeRecallModal(): void
    {
        $this->recallModalOpen = false;
        $this->recallInput = '';
    }

    public function recallNumpadDigit(string $digit): void
    {
        if (strlen($this->recallInput) < 10) {
            $this->recallInput .= $digit;
        }
    }

    public function recallNumpadBackspace(): void
    {
        $this->recallInput = mb_substr($this->recallInput, 0, -1);
    }

    public function recallNumpadClear(): void
    {
        $this->recallInput = '';
    }

    public function recallNumpadSubmit(): void
    {
        if (trim($this->recallInput) === '') {
            return;
        }

        $this->recallCode = $this->recallInput;
        $this->recallModalOpen = false;
        $this->recallOrder();
    }

    public function openManualAmountModal(): void
    {
        if ($this->metodoPago === MetodoPago::EFECTIVO->value) {
            $this->manualAmountModalOpen = true;
        }
    }

    public function closeManualAmountModal(): void
    {
        $this->manualAmountModalOpen = false;
    }

    public function selectProduct(int $productoId): void
    {
        $producto = Producto::query()
            ->porEstablecimiento($this->establishment()->getKey())
            ->find($productoId);

        if (! $producto || $producto->disponibilidad !== DisponibilidadProducto::DISPONIBLE) {
            $this->feedback = 'Este producto ya no está disponible.';

            return;
        }

        if (! $producto->requiere_masa) {
            $this->addProduct($productoId);

            return;
        }

        $this->selectedMasaProductId = $producto->getKey();
        $this->editingMasaLineId = null;
        $this->selectedMasa = '';
        $this->masaModalOpen = true;
    }

    public function editProductMasa(int $lineId): void
    {
        $line = $this->pendingLine($lineId);

        if (! $line?->producto_id || ! $line->producto?->requiere_masa) {
            return;
        }

        $this->selectedMasaProductId = $line->producto_id;
        $this->editingMasaLineId = $line->getKey();
        $this->selectedMasa = (string) data_get($line->configuracion_producto, 'masa.codigo', '');
        $this->masaModalOpen = true;
    }

    public function closeMasaSelector(): void
    {
        $this->masaModalOpen = false;
        $this->selectedMasaProductId = null;
        $this->editingMasaLineId = null;
        $this->selectedMasa = '';
    }

    public function chooseMasa(string $masa): void
    {
        if (MasaPupusa::tryFrom(strtoupper(trim($masa))) !== null) {
            $this->selectedMasa = strtoupper(trim($masa));
        }
    }

    public function saveProductWithMasa(): void
    {
        $producto = $this->selectedMasaProduct;

        if (! $producto || $this->selectedMasa === '') {
            $this->feedback = 'Selecciona si la preparación será de maíz o de arroz.';

            return;
        }

        try {
            if ($this->editingMasaLineId) {
                $line = $this->pendingLine($this->editingMasaLineId);

                if ($line) {
                    app(PedidoService::class)->updatePendingProduct($this->pedido, $line, $this->selectedMasa, auth()->user());
                }
            } else {
                app(PedidoService::class)->addProduct($this->pedido, $producto, auth()->user(), $this->selectedMasa);
            }

            $this->feedback = null;
            $this->closeMasaSelector();
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo agregar el producto.';
        }
    }

    public function openCombo(int $comboId): void
    {
        $combo = $this->availableCombos()->with('opcionesCombo.productos')->find($comboId);

        if (! $combo) {
            $this->feedback = 'Este combo ya no está disponible.';

            return;
        }

        $this->selectedComboId = $combo->getKey();
        $this->editingComboLineId = null;
        $this->comboSelections = $this->emptyComboSelection($combo);
        $this->comboMasa = '';
        $this->comboModalOpen = true;
    }

    public function editCombo(int $lineId): void
    {
        $line = $this->pendingLine($lineId);

        if (! $line?->combo_id) {
            return;
        }

        $combo = $this->availableCombos()->with('opcionesCombo.productos')->find($line->combo_id);

        if (! $combo) {
            $this->feedback = 'Este combo ya no está disponible para editar.';

            return;
        }

        $this->selectedComboId = $combo->getKey();
        $this->editingComboLineId = $line->getKey();
        $this->comboMasa = (string) data_get($line->configuracion_producto, 'masa.codigo', '');
        $this->comboSelections = $this->selectionState($combo, $line->seleccion_combo ?? [], $this->comboMasa);
        $this->comboModalOpen = true;
    }

    public function closeCombo(): void
    {
        $this->comboModalOpen = false;
        $this->selectedComboId = null;
        $this->editingComboLineId = null;
        $this->comboSelections = [];
        $this->comboMasa = '';
    }

    public function changeComboSelection(int $optionId, int $productId, int $delta): void
    {
        $combo = $this->selectedCombo;
        $option = $combo?->opcionesCombo->firstWhere('id', $optionId);

        if (! $combo || ! $option || ! $option->productos->contains('id', $productId)) {
            return;
        }

        $currentValue = $this->comboSelections[(string) $optionId][(string) $productId] ?? 0;
        if (is_array($currentValue)) {
            return;
        }

        $current = (int) $currentValue;
        $next = max(0, $current + $delta);
        $total = $this->comboSelectionTotal($optionId) - $current + $next;

        if ($delta > 0 && $total > (int) $option->cantidad_requerida) {
            return;
        }

        $this->comboSelections[(string) $optionId][(string) $productId] = $next;
    }

    public function changeComboSelectionMass(int $optionId, int $productId, string $masa, int $delta): void
    {
        $combo = $this->selectedCombo;
        $option = $combo?->opcionesCombo->firstWhere('id', $optionId);
        $product = $option?->productos->firstWhere('id', $productId);
        $mass = MasaPupusa::tryFrom(strtoupper(trim($masa)));

        if (! $combo || ! $option || ! $product?->requiere_masa || ! $mass) {
            return;
        }

        $currentBuckets = $this->comboSelections[(string) $optionId][(string) $productId] ?? [];
        if (! is_array($currentBuckets)) {
            $currentBuckets = ['MAIZ' => 0, 'ARROZ' => 0];
        }

        $current = (int) ($currentBuckets[$mass->value] ?? 0);
        $next = max(0, $current + $delta);
        $total = $this->comboSelectionTotal($optionId) - $current + $next;

        if ($delta > 0 && $total > (int) $option->cantidad_requerida) {
            return;
        }

        $currentBuckets[$mass->value] = $next;
        $this->comboSelections[(string) $optionId][(string) $productId] = $currentBuckets;
    }

    public function saveComboSelection(): void
    {
        $combo = $this->selectedCombo;

        if (! $combo || ! $this->comboReady()) {
            $this->feedback = $combo && $this->comboRequiresMasa() && ! $this->comboMassesComplete()
                ? 'Define la masa de cada pupusa del combo.'
                : 'Completa las cantidades requeridas del combo antes de agregarlo.';

            return;
        }

        try {
            if ($this->editingComboLineId) {
                $line = $this->pendingLine($this->editingComboLineId);

                if ($line) {
                    app(PedidoService::class)->updatePendingCombo($this->pedido, $line, $this->comboSelections, auth()->user());
                }
            } else {
                app(PedidoService::class)->addCombo($this->pedido, $combo, $this->comboSelections, auth()->user());
            }

            $this->feedback = null;
            $this->closeCombo();
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo guardar el combo.';
        }
    }

    public function addProduct(int $productoId, ?string $masa = null): void
    {
        try {
            $producto = Producto::query()
                ->porEstablecimiento($this->establishment()->getKey())
                ->findOrFail($productoId);
            app(PedidoService::class)->addProduct($this->pedido, $producto, auth()->user(), $masa);
            $this->feedback = null;
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo agregar el producto.';
        }
    }

    public function incrementLine(int $lineId): void
    {
        $line = $this->pendingLine($lineId);

        if (! $line) {
            return;
        }

        try {
            app(PedidoService::class)->updatePendingQuantity($this->pedido, $line, $line->cantidad + 1);
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first();
        }
    }

    public function decrementLine(int $lineId): void
    {
        $line = $this->pendingLine($lineId);

        if (! $line) {
            return;
        }

        if ($line->cantidad <= 1) {
            $this->removeLine($lineId);

            return;
        }

        try {
            app(PedidoService::class)->updatePendingQuantity($this->pedido, $line, $line->cantidad - 1);
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first();
        }
    }

    public function removeLine(int $lineId): void
    {
        $line = $this->pendingLine($lineId);

        if (! $line) {
            return;
        }

        try {
            app(PedidoService::class)->removePendingLine($this->pedido, $line);

            $this->pedido = $this->pedido->fresh();
            $hasActiveLines = $this->pedido->detalles()
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->exists();

            if (! $hasActiveLines) {
                app(PedidoService::class)->discardEmptyDraft($this->pedido, auth()->user(), 'Se retiró el último producto del pedido.');
                $this->redirect(ServiceSelection::getUrl());

                return;
            }

            $this->feedback = null;
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first();
        }
    }

    public function sendToKitchen(): void
    {
        try {
            $jobs = app(PedidoService::class)->sendPendingBatch($this->pedido, auth()->user());

            $enCola = $jobs->filter(fn ($job): bool => $job->estado === EstadoImpresion::PENDIENTE)->count();
            $sinImpresora = $jobs->count() - $enCola;
            $areas = $jobs->pluck('area')->filter()->map(fn ($area): string => $area->label())->implode(', ');

            $printMessage = $enCola > 0
                ? " {$enCola} en cola de impresión."
                : ' No hay una impresora de comanda configurada.';

            if ($sinImpresora > 0 && $enCola > 0) {
                $printMessage .= " {$sinImpresora} sin impresora.";
            }

            $destino = $areas !== '' ? " ({$areas})" : '';

            $this->feedback = "Comanda enviada{$destino}.{$printMessage} La cuenta sigue abierta.";
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo enviar el pedido.';
        }
    }

    public function sendToCashRegister(): void
    {
        try {
            app(PedidoService::class)->sendToCashRegister($this->pedido, auth()->user());
            session()->flash('pos_feedback', 'La cuenta fue enviada a caja. Espera el cobro en el mostrador.');
            $this->redirect(ServiceSelection::getUrl());
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo enviar el pedido a caja.';
        }
    }

    public function saveAndReturnTables(): void
    {
        $this->redirect(TableSelection::getUrl([
            'tipo' => TipoPedido::MESA->value,
            'entrada' => 'mesas',
        ]));
    }

    public function updatedMetodoPago(string $metodo): void
    {
        if ($metodo === MetodoPago::TARJETA->value) {
            $this->montoRecibido = number_format($this->total, 2, '.', '');
        }
    }

    public function ingresarDigito(string $digito): void
    {
        if ($this->metodoPago !== MetodoPago::EFECTIVO->value) {
            return;
        }

        if (! preg_match('/^[0-9.]$/', $digito)) {
            return;
        }

        $current = $this->montoRecibido;

        if ($digito === '.') {
            if (str_contains($current, '.')) {
                return;
            }

            $this->montoRecibido = $current === '' ? '0.' : $current.'.';

            return;
        }

        $dotPosition = strpos($current, '.');

        if ($dotPosition !== false && strlen(substr($current, $dotPosition + 1)) >= 2) {
            return;
        }

        $this->montoRecibido = $current === '0' ? $digito : $current.$digito;
    }

    public function borrarDigito(): void
    {
        if ($this->metodoPago === MetodoPago::EFECTIVO->value) {
            $this->montoRecibido = mb_substr($this->montoRecibido, 0, -1);
        }
    }

    public function limpiarMonto(): void
    {
        if ($this->metodoPago === MetodoPago::EFECTIVO->value) {
            $this->montoRecibido = '';
        }
    }

    public function usarMontoRapido(string $monto): void
    {
        if ($this->metodoPago === MetodoPago::EFECTIVO->value) {
            $this->montoRecibido = $monto;
        }
    }

    public function usarMontoExacto(): void
    {
        $this->montoRecibido = number_format($this->total, 2, '.', '');
    }

    public function fastCharge(string $monto): void
    {
        $this->metodoPago = MetodoPago::EFECTIVO->value;
        $this->montoRecibido = $monto;
        $this->charge();
    }

    public function charge(): void
    {
        if (! $this->canCharge) {
            $this->feedback = 'Agrega al menos un producto antes de cobrar.';

            return;
        }

        try {
            $tarjeta = $this->metodoPago === MetodoPago::TARJETA->value
                ? ['aprobada' => $this->tarjetaAprobada]
                : null;

            $montoAEnviar = $this->metodoPago === MetodoPago::EFECTIVO->value
                ? ($this->montoRecibido !== '' ? $this->montoRecibido : number_format($this->total, 2, '.', ''))
                : null;

            [, , $ticketResult] = app(CobroService::class)->chargeAndSend(
                $this->pedido,
                MetodoPago::tryFrom($this->metodoPago) ?? MetodoPago::EFECTIVO,
                $montoAEnviar,
                auth()->user(),
                $tarjeta,
            );

            $this->lastTotal = (float) $this->total;
            $this->lastReceived = (float) ($montoAEnviar ?: $this->total);
            $this->lastChange = (float) $this->change;
            $this->lastCode = (string) ($this->pedido->codigoCortoLabel() ?: 'ORDEN #'.$this->pedido->id);

            // La siguiente orden se crea solo cuando el cajero la solicita de forma explícita.
            // Crear este registro aquí dejaba pedidos ABIERTO vacíos en la operación.
            $this->lastNewPedidoId = null;

            $this->manualAmountModalOpen = false;
            $this->changeModalOpen = true;
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo registrar el pago.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function acceptChangeAndNext(): void
    {
        $this->changeModalOpen = false;
        $this->redirect(ServiceSelection::getUrl());
    }

    public function openMesaPicker(): void
    {
        $this->mesaZona = $this->pedido->mesa?->zona ?? ($this->availableZonesForMesaModal[0] ?? '');
        $this->mesaModalOpen = true;
    }

    public function closeMesaPicker(): void
    {
        $this->mesaModalOpen = false;
    }

    public function setMesaZona(string $zona): void
    {
        $this->mesaZona = $zona;
    }

    public function assignTable(int $mesaId): void
    {
        $mesa = $this->mesas->firstWhere('id', $mesaId);

        if (! $mesa) {
            return;
        }

        $wasAssigned = $this->pedido->mesa_id === $mesa->getKey();

        try {
            app(PedidoService::class)->assignTable($this->pedido, $mesa, auth()->user());
            $this->feedback = $wasAssigned
                ? 'La mesa ya estaba asignada a este pedido.'
                : 'Mesa '.$mesa->numero.' asignada. El pedido pasó a "en el local".';
            $this->mesaModalOpen = false;
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo asignar la mesa.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function removeTable(): void
    {
        $this->feedback = 'No se puede cambiar el flujo de una cuenta activa. Finaliza o cancela el pedido y crea uno nuevo.';
    }

    public function getCanCancelSentLineDirectlyProperty(): bool
    {
        return auth()->user()?->can('cancelar_pedido') ?? false;
    }

    public function getCanChangePriceDirectlyProperty(): bool
    {
        return auth()->user()?->can('cambiar_precio_pedido') ?? false;
    }

    public function openSentLineCancelModal(int $lineId, int $qtyToRemove = 0): void
    {
        if ($this->isReadOnly) {
            $this->feedback = 'No puedes modificar ni eliminar productos porque el pedido ya pasó a cobro.';

            return;
        }

        $line = $this->pedido->detalles->firstWhere('id', $lineId);

        if (! $line || $line->tanda_id === null || ! $line->isActive()) {
            return;
        }

        $this->sentLineTargetId = $line->getKey();
        $this->sentLineTargetName = (string) ($line->combo?->nombre ?? $line->producto?->nombre ?? 'Producto');
        $this->sentLineRemoveQty = $qtyToRemove > 0 ? min($qtyToRemove, (int) $line->cantidad) : (int) $line->cantidad;
        $this->sentLineReason = '';
        $this->sentLineAdminUser = '';
        $this->sentLineAdminPin = '';
        $this->sentLineError = null;
        $this->sentLineModalOpen = true;
    }

    public function closeSentLineCancelModal(): void
    {
        $this->sentLineModalOpen = false;
        $this->sentLineTargetId = null;
        $this->sentLineTargetName = '';
        $this->sentLineReason = '';
        $this->sentLineAdminUser = '';
        $this->sentLineAdminPin = '';
        $this->sentLineError = null;
    }

    public function pickSentLineReason(string $motivo): void
    {
        $this->sentLineReason = $motivo;
        $this->sentLineError = null;
    }

    public function confirmSentLineAdjustment(): void
    {
        if (! $this->sentLineTargetId) {
            return;
        }

        $line = $this->pedido->detalles->firstWhere('id', $this->sentLineTargetId);
        if (! $line) {
            $this->closeSentLineCancelModal();

            return;
        }

        try {
            $autorizador = app(AdminAuthorizationService::class)->resolveAuthorizer(
                auth()->user(),
                'cancelar_pedido',
                $this->sentLineAdminUser,
                $this->sentLineAdminPin,
                $this->pedido->establecimiento_id,
            );

            app(PedidoService::class)->adjustSentLine(
                $line,
                $this->sentLineRemoveQty,
                auth()->user(),
                $this->sentLineReason,
                $autorizador,
            );

            $qty = $this->sentLineRemoveQty;
            $name = $this->sentLineTargetName;
            $this->closeSentLineCancelModal();
            $this->refreshPedido();
            $this->feedback = "Anulación autorizada por {$autorizador->nombre} y enviada a cocina (-{$qty} × {$name}).";
        } catch (ValidationException $exception) {
            $this->sentLineError = collect($exception->errors())->flatten()->first() ?? 'No se pudo anular el producto.';
        } catch (\Throwable $exception) {
            $this->sentLineError = $exception->getMessage();
        }
    }

    public function openPriceModal(int $lineId): void
    {
        if (! $this->pedido->isUnpaid()) {
            $this->feedback = 'No puedes cambiar precios de un pedido ya cobrado o cerrado.';

            return;
        }

        $line = $this->pedido->detalles->firstWhere('id', $lineId);
        if (! $line || ! $line->isActive()) {
            return;
        }

        $this->priceTargetLineId = $line->getKey();
        $this->priceTargetName = (string) ($line->combo?->nombre ?? $line->producto?->nombre ?? 'Producto');
        $this->priceCurrentValue = number_format((float) $line->precio_unitario, 2, '.', '');
        $this->priceNewValue = $this->priceCurrentValue;
        $this->priceReason = '';
        $this->priceAdminUser = '';
        $this->priceAdminPin = '';
        $this->priceError = null;
        $this->priceModalOpen = true;
    }

    public function closePriceModal(): void
    {
        $this->priceModalOpen = false;
        $this->priceTargetLineId = null;
        $this->priceTargetName = '';
        $this->priceCurrentValue = '';
        $this->priceNewValue = '';
        $this->priceReason = '';
        $this->priceAdminUser = '';
        $this->priceAdminPin = '';
        $this->priceError = null;
    }

    public function pickPriceReason(string $motivo): void
    {
        $this->priceReason = $motivo;
        $this->priceError = null;
    }

    public function confirmPriceOverride(): void
    {
        if (! $this->priceTargetLineId) {
            return;
        }

        if (! is_numeric($this->priceNewValue) || (float) $this->priceNewValue <= 0) {
            $this->priceError = 'Ingresa un precio válido mayor a $0.00.';

            return;
        }

        $line = $this->pedido->detalles->firstWhere('id', $this->priceTargetLineId);
        if (! $line) {
            $this->closePriceModal();

            return;
        }

        try {
            $autorizador = app(AdminAuthorizationService::class)->resolveAuthorizer(
                auth()->user(),
                'cambiar_precio_pedido',
                $this->priceAdminUser,
                $this->priceAdminPin,
                $this->pedido->establecimiento_id,
            );

            $updated = app(PedidoService::class)->overrideLinePrice(
                $line,
                (float) $this->priceNewValue,
                auth()->user(),
                $this->priceReason,
                $autorizador,
            );

            $name = $this->priceTargetName;
            $newFormatted = $this->money((float) $updated->precio_unitario);
            $this->closePriceModal();
            $this->refreshPedido();
            $this->feedback = "Precio actualizado a {$newFormatted} en {$name} (autorizó: {$autorizador->nombre}).";
        } catch (ValidationException $exception) {
            $this->priceError = collect($exception->errors())->flatten()->first() ?? 'No se pudo cambiar el precio.';
        } catch (\Throwable $exception) {
            $this->priceError = $exception->getMessage();
        }
    }

    public function printPreCuenta(): void
    {
        try {
            $result = app(QueuePreCuentaTicket::class)->handle($this->pedido, auth()->user());

            if ($result->status === QueueTicketResult::NO_PRINTER) {
                $this->feedback = 'No hay una impresora de tickets activa configurada para imprimir la pre-cuenta.';

                return;
            }

            $this->feedback = 'Pre-cuenta enviada a impresión (trabajo #'.$result->trabajo?->getKey().'). El pedido sigue abierto sin cobrar.';
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo imprimir la pre-cuenta.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function togglePropina(): void
    {
        try {
            $activar = ! $this->pedido->propinaActiva();
            $this->pedido = app(PedidoService::class)->setTip($this->pedido, $activar, auth()->user());
            $this->refreshPedido();
            $pct = rtrim(rtrim(number_format((float) config('pos.propina_porcentaje_default', 10.0), 2, '.', ''), '0'), '.');
            $this->feedback = $activar
                ? "Propina ({$pct}%) activada en la cuenta."
                : 'Propina retirada de la cuenta.';
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo actualizar la propina.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function cancelSentLine(int $lineId, string $motivo = 'Anulación desde Punto de Venta'): void
    {
        $line = $this->pedido->detalles->firstWhere('id', $lineId);

        if (! $line) {
            return;
        }

        try {
            app(PedidoService::class)->cancelSentLine($line, auth()->user(), $motivo);
            $this->feedback = 'Producto anulado, aviso enviado a cocina y registrado en auditoría.';
            $this->refreshPedido();
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    private $cachedProducts = [];

    private $cachedRootCategories = null;

    private $cachedCategories = null;

    public function getCategoriesProperty()
    {
        if ($this->cachedCategories === null) {
            $this->cachedCategories = Categoria::query()
                ->porEstablecimiento($this->establishment()->getKey())
                ->where('activa', true)
                ->orderBy('nombre')
                ->limit(100)
                ->get();
        }

        return $this->cachedCategories;
    }

    public function getRootCategoriesProperty()
    {
        if ($this->cachedRootCategories === null) {
            $this->cachedRootCategories = Categoria::query()
                ->porEstablecimiento($this->establishment()->getKey())
                ->groups()
                ->where('activa', true)
                ->orderBy('nombre')
                ->get();
        }

        return $this->cachedRootCategories;
    }

    public function getProductsProperty()
    {
        if ($this->category === 'combos') {
            return collect();
        }

        $establishmentId = $this->establishment()->getKey();
        $cacheKey = $this->category.'|'.$this->search.'|'.$establishmentId;
        if (! isset($this->cachedProducts[$cacheKey])) {
            $this->cachedProducts[$cacheKey] = Producto::query()
                ->with('categoria')
                ->porEstablecimiento($establishmentId)
                ->where('disponibilidad', DisponibilidadProducto::DISPONIBLE->value)
                ->whereHas('categoria', fn ($query) => $query
                    ->where('activa', true)
                    ->porEstablecimiento($establishmentId))
                ->when($this->category !== 'all', function ($query) use ($establishmentId) {
                    $cat = Categoria::query()
                        ->porEstablecimiento($establishmentId)
                        ->find($this->category);

                    if ($cat && $cat->isGroup()) {
                        $childIds = Categoria::query()
                            ->where('parent_id', $cat->id)
                            ->porEstablecimiento($establishmentId)
                            ->pluck('id')
                            ->all();

                        $query->whereIn('categoria_id', array_merge([$cat->id], $childIds));
                    } elseif ($cat) {
                        $query->where('categoria_id', $cat->id);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                })
                ->when($this->search !== '', function ($query) {
                    $query->where('nombre', 'LIKE', '%'.$this->search.'%');
                })
                ->orderBy('nombre')
                ->get();
        }

        return $this->cachedProducts[$cacheKey];
    }

    public function getCombosProperty()
    {
        if ($this->category !== 'combos') {
            return collect();
        }

        return $this->availableCombos()
            ->with('opcionesCombo:id,combo_id,nombre,cantidad_requerida')
            ->orderBy('nombre')
            ->limit(100)
            ->get();
    }

    public function getHasCombosProperty(): bool
    {
        return $this->availableCombos()->exists();
    }

    #[Computed]
    public function selectedCombo(): ?Combo
    {
        if (! $this->selectedComboId) {
            return null;
        }

        return $this->availableCombos()->with('opcionesCombo.productos')->find($this->selectedComboId);
    }

    public function getSelectedMasaProductProperty(): ?Producto
    {
        return $this->selectedMasaProductId
            ? Producto::query()
                ->porEstablecimiento($this->establishment()->getKey())
                ->find($this->selectedMasaProductId)
            : null;
    }

    public function getPendingDetailsProperty()
    {
        return $this->pedido->detalles
            ->whereNull('tanda_id')
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->values();
    }

    public function getSentDetailsProperty()
    {
        return $this->pedido->detalles
            ->whereNotNull('tanda_id')
            ->values();
    }

    public function getTotalProperty(): float
    {
        return $this->pedido->total();
    }

    public function getChangeProperty(): float
    {
        if ($this->metodoPago !== MetodoPago::EFECTIVO->value || ! is_numeric($this->montoRecibido)) {
            return 0.00;
        }

        return max(0, round((float) $this->montoRecibido - $this->total, 2));
    }

    public function getMontosRapidosProperty(): array
    {
        $total = $this->total;
        if ($total <= 0) {
            return ['5.00', '10.00', '20.00', '50.00', '100.00'];
        }

        $presets = [];
        // Exact
        $presets[] = number_format($total, 2, '.', '');

        // Round up to next 5, 10, 20, 50, 100
        $bills = [5, 10, 20, 50, 100];
        foreach ($bills as $bill) {
            if ($bill > $total) {
                $presets[] = number_format((float) $bill, 2, '.', '');
            }
        }

        foreach ($bills as $bill) {
            $formatted = number_format((float) $bill, 2, '.', '');
            if (! in_array($formatted, $presets, true)) {
                $presets[] = $formatted;
            }
        }

        return array_values(array_unique(array_slice($presets, 0, 5)));
    }

    public function getActiveDetailsProperty()
    {
        return $this->pedido->detalles
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->values();
    }

    public function getCanChargeProperty(): bool
    {
        return $this->pedido->tipo_pedido === TipoPedido::PARA_LLEVAR
            && $this->pedido->estado_comercial === EstadoComercialPedido::ABIERTO
            && $this->activeDetails->isNotEmpty()
            && auth()->user()?->can('cobrar_pedido');
    }

    public function getIsTableFlowProperty(): bool
    {
        return $this->pedido->tipo_pedido === TipoPedido::MESA;
    }

    public function getCanRequestAccountProperty(): bool
    {
        return $this->isTableFlow
            && $this->pedido->estado_comercial === EstadoComercialPedido::ABIERTO
            && $this->activeDetails->isNotEmpty()
            && $this->pendingDetails->isEmpty();
    }

    public function getCanSubmitPaymentProperty(): bool
    {
        if (! $this->canCharge) {
            return false;
        }

        if ($this->metodoPago === MetodoPago::TARJETA->value) {
            return $this->tarjetaAprobada;
        }

        return true;
    }

    public function getCanGoToChargeProperty(): bool
    {
        return $this->pedido->estado_comercial === EstadoComercialPedido::PENDIENTE_COBRO
            && $this->activeDetails->isNotEmpty()
            && auth()->user()?->can('cobrar_pedido');
    }

    public function goToCharge(): void
    {
        $this->redirect(ChargeOrder::getUrl(['pedido' => $this->pedido->getKey()]));
    }

    public function getIsDeviceOrderProperty(): bool
    {
        return $this->pedido->origen_pedido === OrigenPedido::DISPOSITIVO;
    }

    public function getIsReadOnlyProperty(): bool
    {
        return $this->pedido->estado_comercial !== EstadoComercialPedido::ABIERTO;
    }

    public function getSimboloMonedaProperty(): string
    {
        return (string) app(ConfiguracionService::class)->get('moneda.simbolo', '$');
    }

    public function getMesasProperty()
    {
        return Mesa::query()
            ->where('establecimiento_id', $this->establishment()->getKey())
            ->where('activa', true)
            ->where('zona', $this->mesaZona)
            ->with(['pedidos' => function ($query): void {
                $query
                    ->where(function ($query): void {
                        $query
                            ->whereIn('estado_comercial', [
                                EstadoComercialPedido::PENDIENTE_COBRO->value,
                                EstadoComercialPedido::COBRADO->value,
                            ])
                            ->orWhere(function ($query): void {
                                $query
                                    ->where('estado_comercial', EstadoComercialPedido::ABIERTO->value)
                                    ->whereHas('detalles', fn ($details) => $details->where('estado_linea', EstadoLineaPedido::ACTIVA->value));
                            });
                    })
                    ->latest('id');
            }])
            ->orderBy('numero')
            ->get();
    }

    /** Ubicaciones activas para el modal de cambio de mesa, en orden. */
    public function getAvailableZonesForMesaModalProperty(): array
    {
        $estId = $this->establishment()->getKey();

        $conMesas = Mesa::query()
            ->where('establecimiento_id', $estId)
            ->where('activa', true)
            ->distinct()
            ->pluck('zona')
            ->all();

        return UbicacionMesa::query()
            ->where('establecimiento_id', $estId)
            ->where('activa', true)
            ->where('flujo', FlujoUbicacionMesa::MESAS->value)
            ->whereIn('nombre', $conMesas)
            ->orderBy('orden')
            ->pluck('nombre')
            ->all();
    }

    public function comboSelectionTotal(int $optionId): int
    {
        return collect($this->comboSelections[(string) $optionId] ?? [])->sum(
            fn ($quantity): int => is_array($quantity)
                ? collect($quantity)->sum(fn ($massQuantity): int => (int) $massQuantity)
                : (int) $quantity
        );
    }

    public function comboRequiresMasa(): bool
    {
        $combo = $this->selectedCombo;

        if (! $combo) {
            return false;
        }

        foreach ($combo->opcionesCombo as $option) {
            foreach ($option->productos as $product) {
                $selection = $this->comboSelections[(string) $option->getKey()][(string) $product->getKey()] ?? 0;
                $quantity = is_array($selection)
                    ? collect($selection)->sum(fn ($value): int => (int) $value)
                    : (int) $selection;

                if ($quantity > 0 && $product->requiere_masa) {
                    return true;
                }
            }
        }

        return false;
    }

    public function comboReady(): bool
    {
        $combo = $this->selectedCombo;

        if (! $combo) {
            return false;
        }

        $selectionsReady = $combo->opcionesCombo->every(function ($option): bool {
            $total = $this->comboSelectionTotal($option->getKey());

            return $option->es_obligatorio
                ? $total === (int) $option->cantidad_requerida
                : ($total === 0 || $total === (int) $option->cantidad_requerida);
        });

        return $selectionsReady && $this->comboMassesComplete();
    }

    public function comboMassesComplete(): bool
    {
        $combo = $this->selectedCombo;

        if (! $combo) {
            return false;
        }

        foreach ($combo->opcionesCombo as $option) {
            foreach ($option->productos as $product) {
                if (! $product->requiere_masa) {
                    continue;
                }

                $selection = $this->comboSelections[(string) $option->getKey()][(string) $product->getKey()] ?? 0;
                $quantity = is_array($selection)
                    ? collect($selection)->sum(fn ($value): int => (int) $value)
                    : (int) $selection;

                if ($quantity > 0 && ! is_array($selection)) {
                    return false;
                }

                if ($quantity > 0 && collect($selection)->keys()->filter(fn ($mass): bool => MasaPupusa::tryFrom((string) $mass) === null)->isNotEmpty()) {
                    return false;
                }
            }
        }

        return true;
    }

    public function comboLineSummary(DetallePedido $line): string
    {
        return app(OrderLinePresenter::class)->comboSummary($line);
    }

    private function pendingLine(int $lineId): ?DetallePedido
    {
        return $this->pedido->detalles
            ->first(fn (DetallePedido $line): bool => $line->getKey() === $lineId && $line->isPending());
    }

    private function refreshPedido(): void
    {
        $this->pedido->refresh()->load([
            'mesa',
            'detalles.producto',
            'detalles.combo',
            'detalles.tanda',
        ]);
    }

    public function openLineNoteModal(int $lineId): void
    {
        if ($this->isReadOnly) {
            return;
        }

        $line = $this->pendingLine($lineId);
        if (! $line) {
            return;
        }

        $this->noteScope = 'line';
        $this->noteTargetLineId = $line->getKey();
        $this->noteTargetTitle = (string) ($line->combo?->nombre ?? $line->producto?->nombre ?? 'Producto');
        $this->noteDraft = (string) data_get($line->configuracion_producto, 'nota', '');
        $this->noteError = null;
        $this->noteModalOpen = true;
    }

    public function openOrderCommentModal(): void
    {
        if ($this->isReadOnly) {
            return;
        }

        $this->noteScope = 'order';
        $this->noteTargetLineId = null;
        $this->noteTargetTitle = 'Comentario general de la orden';
        $this->noteDraft = (string) ($this->pedido->comentario_cocina ?? '');
        $this->noteError = null;
        $this->noteModalOpen = true;
    }

    public function closeNoteModal(): void
    {
        $this->noteModalOpen = false;
        $this->noteTargetLineId = null;
        $this->noteTargetTitle = '';
        $this->noteDraft = '';
        $this->noteError = null;
    }

    public function saveKitchenNote(?string $texto = null): void
    {
        $this->noteError = null;
        $contenido = $texto !== null ? $texto : $this->noteDraft;

        try {
            if ($this->noteScope === 'order') {
                app(PedidoService::class)->setOrderKitchenComment($this->pedido, $contenido, auth()->user());
                $this->feedback = trim($contenido) === ''
                    ? 'Comentario general de la orden eliminado.'
                    : 'Comentario general guardado para cocina.';
            } else {
                $line = $this->noteTargetLineId ? $this->pendingLine($this->noteTargetLineId) : null;
                if (! $line) {
                    $this->noteError = 'El producto ya no está pendiente de enviar a cocina.';

                    return;
                }

                app(PedidoService::class)->setLineNote($this->pedido, $line, $contenido, auth()->user());
                $this->feedback = trim($contenido) === ''
                    ? 'Comentario del producto eliminado.'
                    : 'Comentario guardado para cocina.';
            }

            $this->closeNoteModal();
            $this->refreshPedido();
        } catch (ValidationException $exception) {
            $this->noteError = collect($exception->errors())->flatten()->first() ?? 'No se pudo guardar el comentario.';
        } catch (\Throwable $exception) {
            $this->noteError = $exception->getMessage();
        }
    }

    private function availableCombos(): Builder
    {
        return Combo::query()
            ->porEstablecimiento($this->establishment()->getKey())
            ->where('disponibilidad', DisponibilidadProducto::DISPONIBLE->value);
    }

    private function emptyComboSelection(Combo $combo): array
    {
        return $combo->opcionesCombo->mapWithKeys(fn ($option): array => [
            (string) $option->getKey() => $option->productos->mapWithKeys(fn (Producto $product): array => [
                (string) $product->getKey() => $product->requiere_masa
                    ? ['MAIZ' => 0, 'ARROZ' => 0]
                    : 0,
            ])->all(),
        ])->all();
    }

    private function selectionState(Combo $combo, array $storedSelection, string $defaultMass = ''): array
    {
        $state = $this->emptyComboSelection($combo);

        foreach ($storedSelection as $group) {
            $optionId = (string) ($group['opcion_combo_id'] ?? '');

            foreach ($group['items'] ?? [] as $item) {
                $productId = (string) ($item['producto_id'] ?? '');

                if (isset($state[$optionId][$productId])) {
                    $quantity = (int) ($item['cantidad'] ?? 0);
                    $storedMass = strtoupper((string) data_get($item, 'masa.codigo', $defaultMass));

                    if (is_array($state[$optionId][$productId])) {
                        if (MasaPupusa::tryFrom($storedMass)) {
                            $state[$optionId][$productId][$storedMass] += $quantity;
                        }
                    } else {
                        $state[$optionId][$productId] = $quantity;
                    }
                }
            }
        }

        return $state;
    }
}
