<?php

namespace App\Services;

use App\Contracts\AuditLoggerInterface;
use App\Contracts\EstablishmentContextInterface;
use App\Enums\DisponibilidadProducto;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoImpresion;
use App\Enums\EstadoLineaPedido;
use App\Enums\EstadoMesa;
use App\Enums\MasaPupusa;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use App\Jobs\ProcessPrintJob;
use App\Models\Combo;
use App\Models\DetallePedido;
use App\Models\Establecimiento;
use App\Models\EventoAuditoria;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\Orders\ComboSelectionValidator;
use App\Services\Orders\PedidoNumberService;
use App\Services\Printing\ComandaDispatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PedidoService
{
    public function __construct(
        private readonly EstablishmentContextInterface $establishmentContext,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly ComboSelectionValidator $comboSelectionValidator,
        private readonly PedidoNumberService $pedidoNumberService,
        private readonly ComandaDispatcher $comandaDispatcher,
        private readonly PoliticaFlujosPos $flowPolicy,
    ) {}

    public function startOrder(
        TipoPedido $tipo,
        User $actor,
        ?int $mesaId = null,
        OrigenPedido $origen = OrigenPedido::CAJA,
        ?string $nombreCliente = null,
        bool $forzarNuevaCuenta = false,
    ): Pedido {
        return DB::transaction(function () use ($tipo, $actor, $mesaId, $origen, $nombreCliente, $forzarNuevaCuenta): Pedido {
            $establecimientoId = $this->establishmentId();

            Establecimiento::query()->lockForUpdate()->findOrFail($establecimientoId);
            $this->flowPolicy->assertPuedeIniciar($tipo, true);

            $this->ensureActiveCashSession($establecimientoId);

            $mesa = null;

            if ($tipo === TipoPedido::MESA || ($mesaId !== null && $forzarNuevaCuenta)) {
                if (! $mesaId) {
                    throw ValidationException::withMessages([
                        'mesa' => 'Selecciona una mesa para continuar.',
                    ]);
                }

                $mesa = Mesa::query()
                    ->where('establecimiento_id', $establecimientoId)
                    ->lockForUpdate()
                    ->find($mesaId);

                if (! $mesa) {
                    throw (new ModelNotFoundException)->setModel(Mesa::class, [$mesaId]);
                }

                if (! $forzarNuevaCuenta) {
                    $activeOrder = $mesa->pedidos()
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
                        ->latest('id')
                        ->first();

                    if ($activeOrder) {
                        return $activeOrder->load(['mesa', 'detalles.producto', 'detalles.tanda']);
                    }

                    if ($mesa->estado !== EstadoMesa::LIBRE) {
                        $mesa->update(['estado' => EstadoMesa::LIBRE]);
                    }
                }
            }

            $codigoCorto = $this->pedidoNumberService->nextShortCode($establecimientoId);
            $activarPropina = $tipo === TipoPedido::MESA && (bool) config('pos.propina_auto_mesa', true);
            $porcentajePropina = $activarPropina ? round((float) config('pos.propina_porcentaje_default', 10.0), 2) : 0.0;

            $pedido = Pedido::create([
                'numero_seguimiento' => $this->pedidoNumberService->nextTracking(),
                'tipo_pedido' => $tipo,
                'mesa_id' => $mesa?->id,
                'nombre_cliente' => $this->normalizarNombreCliente($nombreCliente),
                'establecimiento_id' => $establecimientoId,
                'usuario_id' => $actor->getKey(),
                'origen_pedido' => $origen,
                'codigo_corto' => $codigoCorto,
                'fecha_codigo' => now()->toDateString(),
                'estado_comercial' => EstadoComercialPedido::ABIERTO,
                'propina_activa' => $activarPropina && $porcentajePropina > 0.0,
                'propina_porcentaje' => $porcentajePropina,
                'propina_monto' => 0,
            ]);

            if ($mesa) {
                $mesa->update(['estado' => EstadoMesa::OCUPADA]);
            }

            $this->audit($pedido, $actor, 'pedido_creado', [
                'tipo_pedido' => $tipo->value,
                'origen_pedido' => $origen->value,
                'codigo_corto' => $codigoCorto,
                'mesa_id' => $mesa?->id,
            ]);

            return $pedido->load(['mesa', 'detalles.producto', 'detalles.tanda']);
        });
    }

    public function setCustomerName(Pedido $pedido, ?string $nombreCliente, User $actor): Pedido
    {
        return DB::transaction(function () use ($pedido, $nombreCliente, $actor): Pedido {
            $pedido = $this->lockPedido($pedido);

            if (! $pedido->estado_comercial->isPayable()) {
                throw ValidationException::withMessages([
                    'nombre_cliente' => 'Solo puedes editar el cliente de un pedido abierto o pendiente de cobro.',
                ]);
            }

            $nombre = $this->normalizarNombreCliente($nombreCliente);

            $pedido->update(['nombre_cliente' => $nombre]);

            $this->audit($pedido, $actor, 'nombre_cliente_actualizado', [
                'tiene_nombre' => $nombre !== null,
            ]);

            return $pedido->fresh();
        });
    }

    public function setOrderKitchenComment(Pedido $pedido, ?string $comentario, User $actor): Pedido
    {
        return DB::transaction(function () use ($pedido, $comentario, $actor): Pedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $limpio = $this->normalizarComentario($comentario, 200, 'comentario_cocina');
            $pedido->update(['comentario_cocina' => $limpio]);

            $this->audit($pedido, $actor, 'comentario_cocina_actualizado', [
                'tiene_comentario' => $limpio !== null,
            ]);

            return $pedido->fresh();
        });
    }

    public function setLineNote(Pedido $pedido, DetallePedido $detalle, ?string $nota, User $actor): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $detalle, $nota, $actor): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $line = $pedido->detalles()
                ->whereKey($detalle->getKey())
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->whereNull('tanda_id')
                ->lockForUpdate()
                ->first();

            if (! $line) {
                throw ValidationException::withMessages([
                    'nota' => 'Solo puedes editar comentarios en productos pendientes antes de enviarlos a cocina.',
                ]);
            }

            $limpia = $this->normalizarComentario($nota, 120, 'nota');
            $config = is_array($line->configuracion_producto) ? $line->configuracion_producto : [];

            if ($limpia === null) {
                unset($config['nota']);
            } else {
                $config['nota'] = $limpia;
            }

            $line->update([
                'configuracion_producto' => $config !== [] ? $config : null,
            ]);

            $this->audit($pedido, $actor, 'linea_nota_actualizada', [
                'detalle_id' => $line->getKey(),
                'tiene_nota' => $limpia !== null,
            ]);

            return $line->fresh(['producto', 'combo', 'tanda']);
        });
    }

    public function setCustomerEmail(Pedido $pedido, ?string $correoCliente, User $actor): Pedido
    {
        return DB::transaction(function () use ($pedido, $correoCliente, $actor): Pedido {
            $pedido = $this->lockPedido($pedido);

            if (! $pedido->estado_comercial->isPayable()) {
                throw ValidationException::withMessages([
                    'correo_cliente' => 'Solo puedes editar el correo de un pedido abierto o pendiente de cobro.',
                ]);
            }

            $correo = $this->normalizarCorreoCliente($correoCliente);

            $pedido->update(['correo_cliente' => $correo]);

            $this->audit($pedido, $actor, 'correo_cliente_actualizado', [
                'tiene_correo' => $correo !== null,
            ]);

            return $pedido->fresh();
        });
    }

    private function normalizarCorreoCliente(?string $correo): ?string
    {
        $clean = strtolower(trim((string) $correo));

        if ($clean === '') {
            return null;
        }

        $length = mb_strlen($clean);
        if ($length < 6 || $length > 100 || ! filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'correo_cliente' => 'Ingresa un correo electrónico válido (entre 6 y 100 caracteres) o déjalo vacío.',
            ]);
        }

        return $clean;
    }

    public function discardEmptyDraft(Pedido $pedido, User $actor, string $motivo = 'Borrador vacío abandonado'): bool
    {
        return DB::transaction(function () use ($pedido): bool {
            $pedido = $this->lockPedido($pedido);

            if ($pedido->estado_comercial !== EstadoComercialPedido::ABIERTO) {
                return false;
            }

            return $this->eliminarBorrador($pedido);
        });
    }

    public function discardEmptyDraftsForUser(User $actor): int
    {
        return $this->discardEmptyDrafts($actor, $actor->getKey());
    }

    public function discardEmptyDraftsForEstablishment(User $actor): int
    {
        return $this->discardEmptyDrafts($actor);
    }

    /**
     * Elimina solo borradores vacíos antiguos de cualquier sucursal. Se usa en
     * la limpieza programada; nunca debe ejecutarse al navegar por el POS.
     */
    public function purgeStaleEmptyDrafts(int $minAgeHours = 24, ?int $establishmentId = null): int
    {
        $threshold = now()->subHours(max(1, $minAgeHours));

        return DB::transaction(function () use ($threshold, $establishmentId): int {
            $drafts = Pedido::query()
                ->when($establishmentId !== null, fn ($query) => $query->where('establecimiento_id', $establishmentId))
                ->where('estado_comercial', EstadoComercialPedido::ABIERTO->value)
                ->where('updated_at', '<=', $threshold)
                ->whereDoesntHave('detalles', fn ($query) => $query->where('estado_linea', EstadoLineaPedido::ACTIVA->value))
                ->whereDoesntHave('detalles', fn ($query) => $query->whereNotNull('tanda_id'))
                ->whereDoesntHave('pago')
                ->whereDoesntHave('trabajosImpresion')
                ->whereDoesntHave('documentosFiscales')
                ->whereDoesntHave('tandas')
                ->lockForUpdate()
                ->get();

            $eliminadosIds = [];

            foreach ($drafts as $draft) {
                if ($this->eliminarBorrador($draft)) {
                    $eliminadosIds[] = (int) $draft->getKey();
                }
            }

            if ($eliminadosIds !== []) {
                Log::info('Borradores vacíos antiguos eliminados.', [
                    'ids' => $eliminadosIds,
                    'total' => count($eliminadosIds),
                ]);
            }

            return count($eliminadosIds);
        });
    }

    private function discardEmptyDrafts(User $actor, ?int $userId = null): int
    {
        return DB::transaction(function () use ($userId): int {
            $drafts = Pedido::query()
                ->where('establecimiento_id', $this->establishmentId())
                ->where('estado_comercial', EstadoComercialPedido::ABIERTO->value)
                ->when($userId !== null, fn ($query) => $query->where('usuario_id', $userId))
                ->whereDoesntHave('detalles', fn ($query) => $query->where('estado_linea', EstadoLineaPedido::ACTIVA->value))
                ->whereDoesntHave('pago')
                ->lockForUpdate()
                ->get();

            $eliminados = 0;

            foreach ($drafts as $draft) {
                if ($this->eliminarBorrador($draft)) {
                    $eliminados++;
                }
            }

            return $eliminados;
        });
    }

    /**
     * Elimina físicamente un borrador sin actividad. Si ya tiene líneas activas,
     * comandas, pagos, tandas o documentos fiscales, no se toca.
     */
    private function eliminarBorrador(Pedido $pedido): bool
    {
        if (! $this->puedeEliminarBorrador($pedido)) {
            return false;
        }

        $codigo = $pedido->codigo_corto;
        $fecha = $pedido->fecha_codigo?->toDateString();
        $establecimientoId = (int) $pedido->establecimiento_id;
        $mesaId = $pedido->mesa_id;

        EventoAuditoria::query()
            ->where('entidad_tipo', Pedido::class)
            ->where('entidad_id', $pedido->getKey())
            ->delete();

        $pedido->delete();

        if ($mesaId) {
            Mesa::query()->find($mesaId)?->liberarSiSinPedidosActivos();
        }

        $this->pedidoNumberService->releaseLastCode($establecimientoId, $codigo, $fecha);

        return true;
    }

    private function puedeEliminarBorrador(Pedido $pedido): bool
    {
        if ($pedido->pago()->exists()
            || $pedido->trabajosImpresion()->exists()
            || $pedido->documentosFiscales()->exists()
            || $pedido->tandas()->exists()) {
            return false;
        }

        return ! $pedido->detalles()
            ->where(function ($query): void {
                $query
                    ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                    ->orWhereNotNull('tanda_id');
            })
            ->exists();
    }

    public function addProduct(Pedido $pedido, Producto $producto, User $actor, ?string $masa = null): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $producto, $actor, $masa): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $producto = Producto::query()->lockForUpdate()->findOrFail($producto->getKey());

            if ($producto->establecimiento_id !== null
                && $pedido->establecimiento_id !== null
                && (int) $producto->establecimiento_id !== (int) $pedido->establecimiento_id) {
                throw ValidationException::withMessages([
                    'producto' => 'El producto pertenece a otra sucursal.',
                ]);
            }

            if ($producto->disponibilidad !== DisponibilidadProducto::DISPONIBLE) {
                throw ValidationException::withMessages([
                    'producto' => "{$producto->nombre} no está disponible para venta.",
                ]);
            }

            $configuracion = $this->productConfiguration($producto, $masa);
            $detalle = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->where('producto_id', $producto->getKey())
                ->whereNull('combo_id')
                ->lockForUpdate()
                ->get()
                ->first(fn (DetallePedido $line): bool => $this->sameConfiguration($line->configuracion_producto, $configuracion));

            if ($detalle) {
                $detalle->increment('cantidad');
            } else {
                $detalle = $pedido->detalles()->create([
                    'tanda_id' => null,
                    'estado_linea' => EstadoLineaPedido::ACTIVA,
                    'producto_id' => $producto->getKey(),
                    'combo_id' => null,
                    'cantidad' => 1,
                    'precio_unitario' => $producto->precio,
                    'configuracion_producto' => $configuracion,
                ]);
            }

            $this->audit($pedido, $actor, 'producto_agregado', [
                'producto_id' => $producto->getKey(),
                'detalle_id' => $detalle->getKey(),
                'configuracion_producto' => $configuracion,
            ]);

            return $detalle->fresh(['producto', 'tanda']);
        });
    }

    public function addCombo(Pedido $pedido, Combo $combo, array $selection, User $actor, ?string $masa = null): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $combo, $selection, $actor, $masa): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $combo = Combo::query()
                ->with('opcionesCombo.productos')
                ->lockForUpdate()
                ->findOrFail($combo->getKey());

            if ($combo->establecimiento_id !== null
                && $pedido->establecimiento_id !== null
                && (int) $combo->establecimiento_id !== (int) $pedido->establecimiento_id) {
                throw ValidationException::withMessages([
                    'combo' => 'El combo pertenece a otra sucursal.',
                ]);
            }

            if ($combo->disponibilidad !== DisponibilidadProducto::DISPONIBLE) {
                throw ValidationException::withMessages([
                    'combo' => "{$combo->nombre} no está disponible para venta.",
                ]);
            }

            $normalized = $this->comboSelectionValidator->normalize($combo, $selection);
            $configuracion = $this->comboConfiguration($combo, $normalized, $masa);
            $sameLine = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->where('combo_id', $combo->getKey())
                ->whereNull('producto_id')
                ->lockForUpdate()
                ->get()
                ->first(fn (DetallePedido $line): bool => $this->comboSelectionValidator->same($line->seleccion_combo, $normalized)
                    && $this->sameConfiguration($line->configuracion_producto, $configuracion));

            if ($sameLine) {
                $sameLine->increment('cantidad');
                $detail = $sameLine->fresh(['combo', 'tanda']);
            } else {
                $detail = $pedido->detalles()->create([
                    'tanda_id' => null,
                    'estado_linea' => EstadoLineaPedido::ACTIVA,
                    'producto_id' => null,
                    'combo_id' => $combo->getKey(),
                    'cantidad' => 1,
                    'precio_unitario' => $combo->precio_fijo,
                    'seleccion_combo' => $normalized,
                    'configuracion_producto' => $configuracion,
                ])->load(['combo', 'tanda']);
            }

            $this->audit($pedido, $actor, 'combo_agregado', [
                'combo_id' => $combo->getKey(),
                'detalle_id' => $detail->getKey(),
                'seleccion_combo' => $normalized,
                'configuracion_producto' => $configuracion,
            ]);

            return $detail;
        });
    }

    public function updatePendingCombo(Pedido $pedido, DetallePedido $detail, array $selection, User $actor, ?string $masa = null): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $detail, $selection, $actor, $masa): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $detail = $pedido->detalles()->whereKey($detail->getKey())->lockForUpdate()->firstOrFail();

            if (! $detail->isPending() || ! $detail->combo_id) {
                throw ValidationException::withMessages([
                    'combo' => 'Solo puedes editar combos pendientes.',
                ]);
            }

            $combo = Combo::query()->with('opcionesCombo.productos')->lockForUpdate()->findOrFail($detail->combo_id);
            $normalized = $this->comboSelectionValidator->normalize($combo, $selection);
            $configuracion = $this->comboConfiguration($combo, $normalized, $masa);

            $otherLine = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->where('combo_id', $combo->getKey())
                ->whereNull('producto_id')
                ->where('id', '<>', $detail->getKey())
                ->lockForUpdate()
                ->get()
                ->first(fn (DetallePedido $line): bool => $this->comboSelectionValidator->same($line->seleccion_combo, $normalized)
                    && $this->sameConfiguration($line->configuracion_producto, $configuracion));

            if ($otherLine) {
                $otherLine->increment('cantidad', $detail->cantidad);
                $detail->delete();
                $updated = $otherLine->fresh(['combo', 'tanda']);
            } else {
                $detail->update([
                    'seleccion_combo' => $normalized,
                    'configuracion_producto' => $configuracion,
                ]);
                $updated = $detail->fresh(['combo', 'tanda']);
            }

            $this->audit($pedido, $actor, 'combo_editado', [
                'combo_id' => $combo->getKey(),
                'detalle_id' => $updated->getKey(),
                'seleccion_combo' => $normalized,
                'configuracion_producto' => $configuracion,
            ]);

            return $updated;
        });
    }

    public function restorePendingCombo(Pedido $pedido, int $comboId, int $quantity, string $price, array $selection, ?string $masa = null): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $comboId, $quantity, $price, $selection, $masa): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);
            $combo = Combo::query()->with('opcionesCombo.productos')->findOrFail($comboId);
            $normalized = $this->comboSelectionValidator->normalize($combo, $selection);
            $configuracion = $this->comboConfiguration($combo, $normalized, $masa);

            $sameLine = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->where('combo_id', $comboId)
                ->whereNull('producto_id')
                ->lockForUpdate()
                ->get()
                ->first(fn (DetallePedido $line): bool => $this->comboSelectionValidator->same($line->seleccion_combo, $normalized)
                    && $this->sameConfiguration($line->configuracion_producto, $configuracion));

            if ($sameLine) {
                $sameLine->increment('cantidad', $quantity);

                return $sameLine->fresh(['combo']);
            }

            return $pedido->detalles()->create([
                'tanda_id' => null,
                'estado_linea' => EstadoLineaPedido::ACTIVA,
                'producto_id' => null,
                'combo_id' => $comboId,
                'cantidad' => $quantity,
                'precio_unitario' => $price,
                'seleccion_combo' => $normalized,
                'configuracion_producto' => $configuracion,
            ])->load('combo');
        });
    }

    public function updatePendingProduct(Pedido $pedido, DetallePedido $detail, string $masa, User $actor): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $detail, $masa): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $detail = $pedido->detalles()
                ->whereKey($detail->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $detail->isPending() || ! $detail->producto_id) {
                throw ValidationException::withMessages([
                    'producto' => 'Solo puedes editar productos pendientes.',
                ]);
            }

            $producto = Producto::query()->lockForUpdate()->findOrFail($detail->producto_id);
            $configuracion = $this->productConfiguration($producto, $masa);

            $otherLine = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->where('producto_id', $producto->getKey())
                ->whereNull('combo_id')
                ->where('id', '<>', $detail->getKey())
                ->lockForUpdate()
                ->get()
                ->first(fn (DetallePedido $line): bool => $this->sameConfiguration($line->configuracion_producto, $configuracion));

            if ($otherLine) {
                $otherLine->increment('cantidad', $detail->cantidad);
                $detail->delete();

                return $otherLine->fresh(['producto', 'tanda']);
            }

            $detail->update(['configuracion_producto' => $configuracion]);

            return $detail->fresh(['producto', 'tanda']);
        });
    }

    public function updatePendingQuantity(Pedido $pedido, DetallePedido $detalle, int $cantidad): void
    {
        DB::transaction(function () use ($pedido, $detalle, $cantidad): void {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $detalle = $pedido->detalles()
                ->whereKey($detalle->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $detalle->isPending()) {
                throw ValidationException::withMessages([
                    'detalle' => 'Solo puedes modificar productos que aún no se han enviado a cocina.',
                ]);
            }

            if ($cantidad < 1) {
                $detalle->delete();

                return;
            }

            $detalle->update(['cantidad' => $cantidad]);
        });
    }

    public function removePendingLine(Pedido $pedido, DetallePedido $detalle): void
    {
        $this->updatePendingQuantity($pedido, $detalle, 0);
    }

    public function restorePendingLine(Pedido $pedido, int $productoId, int $cantidad, string $precioUnitario, ?string $masa = null): DetallePedido
    {
        return DB::transaction(function () use ($pedido, $productoId, $cantidad, $precioUnitario, $masa): DetallePedido {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);
            $producto = Producto::query()->findOrFail($productoId);
            $configuracion = $this->productConfiguration($producto, $masa);

            $detalle = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->where('producto_id', $productoId)
                ->whereNull('combo_id')
                ->lockForUpdate()
                ->get()
                ->first(fn (DetallePedido $line): bool => $this->sameConfiguration($line->configuracion_producto, $configuracion));

            if ($detalle) {
                $detalle->increment('cantidad', $cantidad);
            } else {
                $detalle = $pedido->detalles()->create([
                    'tanda_id' => null,
                    'estado_linea' => EstadoLineaPedido::ACTIVA,
                    'producto_id' => $productoId,
                    'combo_id' => null,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precioUnitario,
                    'configuracion_producto' => $configuracion,
                ]);
            }

            return $detalle->fresh(['producto']);
        });
    }

    /**
     * @return Collection<int, TrabajoImpresion>
     */
    public function sendPendingBatch(Pedido $pedido, User $actor): Collection
    {
        return DB::transaction(function () use ($pedido, $actor): Collection {
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $pendingLines = $pedido->detalles()
                ->whereNull('tanda_id')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->lockForUpdate()
                ->get();

            if ($pendingLines->isEmpty()) {
                throw ValidationException::withMessages([
                    'pedido' => 'Agrega al menos un producto nuevo antes de enviar a cocina.',
                ]);
            }

            $jobs = $this->comandaDispatcher->dispatch($pedido, $pendingLines);

            $conImpresora = $jobs->contains(
                fn (TrabajoImpresion $job): bool => $job->estado === EstadoImpresion::PENDIENTE,
            );

            $this->audit($pedido, $actor, $conImpresora ? 'comanda_en_cola' : 'comanda_sin_impresora', [
                'trabajos_impresion' => $jobs->map(fn (TrabajoImpresion $job): array => [
                    'id' => $job->getKey(),
                    'area' => $job->area?->value,
                    'estado' => $job->estado->value,
                ])->values()->all(),
            ]);

            $this->audit($pedido, $actor, 'pedido_enviado_cocina', [
                'trabajo_impresion_ids' => $jobs->pluck('id')->all(),
                'detalles' => $pendingLines->map(fn (DetallePedido $detalle): array => [
                    'id' => $detalle->getKey(),
                    'producto_id' => $detalle->producto_id,
                    'cantidad' => $detalle->cantidad,
                ])->values()->all(),
            ]);

            $jobs->each(function (TrabajoImpresion $job): void {
                if ($job->estado === EstadoImpresion::PENDIENTE) {
                    ProcessPrintJob::dispatch($job->getKey())->afterCommit();
                }
            });

            return $jobs;
        });
    }

    public function sendToCashRegister(Pedido $pedido, User $actor): Pedido
    {
        return DB::transaction(function () use ($pedido, $actor): Pedido {
            $pedido = $this->lockPedido($pedido);

            if ($pedido->tipo_pedido !== TipoPedido::MESA) {
                throw ValidationException::withMessages([
                    'pedido' => 'Solo las cuentas de mesa se envían a caja para cobrar después.',
                ]);
            }

            if ($pedido->estado_comercial !== EstadoComercialPedido::ABIERTO) {
                throw ValidationException::withMessages([
                    'pedido' => 'Este pedido ya fue enviado a caja.',
                ]);
            }

            $activeLines = $pedido->detalles()
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->lockForUpdate()
                ->get();

            if ($activeLines->isEmpty()) {
                throw ValidationException::withMessages([
                    'pedido' => 'Agrega al menos un producto antes de enviar la cuenta a caja.',
                ]);
            }

            if ($activeLines->contains(fn (DetallePedido $line): bool => $line->tanda_id === null)) {
                throw ValidationException::withMessages([
                    'pedido' => 'Envía primero todos los productos pendientes a cocina.',
                ]);
            }

            $pedido->update(['estado_comercial' => EstadoComercialPedido::PENDIENTE_COBRO]);

            $this->audit($pedido, $actor, 'pedido_enviado_caja', [
                'origen_pedido' => $pedido->origen_pedido?->value,
                'codigo_corto' => $pedido->codigo_corto,
                'total_lineas' => $activeLines->count(),
            ]);

            return $pedido->fresh(['mesa', 'detalles.producto', 'detalles.tanda']);
        });
    }

    public function assignTable(Pedido $pedido, Mesa $mesa, User $actor): Pedido
    {
        return DB::transaction(function () use ($pedido, $mesa, $actor): Pedido {
            $establishmentId = $this->establishmentId();
            Establecimiento::query()->lockForUpdate()->findOrFail($establishmentId);
            $this->flowPolicy->assertPuedeIniciar(TipoPedido::MESA, true);
            $pedido = $this->lockPedido($pedido);
            $this->ensureEditable($pedido);

            $mesa = Mesa::query()
                ->where('establecimiento_id', $establishmentId)
                ->lockForUpdate()
                ->findOrFail($mesa->getKey());

            if ($pedido->mesa_id === $mesa->getKey()) {
                return $pedido->fresh(['mesa', 'detalles.producto', 'detalles.tanda']);
            }

            $activeStates = [
                EstadoComercialPedido::ABIERTO->value,
                EstadoComercialPedido::PENDIENTE_COBRO->value,
                EstadoComercialPedido::COBRADO->value,
            ];

            $otherOrder = $mesa->pedidos()
                ->whereIn('estado_comercial', $activeStates)
                ->where('id', '<>', $pedido->getKey())
                ->exists();

            if ($otherOrder) {
                throw ValidationException::withMessages([
                    'mesa' => "La mesa {$mesa->numero} ya tiene una cuenta abierta.",
                ]);
            }

            if (! in_array($mesa->estado, [EstadoMesa::LIBRE, EstadoMesa::OCUPADA], true)) {
                throw ValidationException::withMessages([
                    'mesa' => 'La mesa no está disponible en este momento.',
                ]);
            }

            $previousMesaId = $pedido->mesa_id;

            if ($previousMesaId && $previousMesaId !== $mesa->getKey()) {
                $previousMesa = Mesa::query()->find($previousMesaId);

                $stillUsed = $previousMesa
                    ? $previousMesa->pedidos()
                        ->whereIn('estado_comercial', $activeStates)
                        ->where('id', '<>', $pedido->getKey())
                        ->exists()
                    : false;

                if ($previousMesa && ! $stillUsed) {
                    $previousMesa->update(['estado' => EstadoMesa::LIBRE]);
                }
            }

            $pedido->update([
                'mesa_id' => $mesa->getKey(),
                'tipo_pedido' => TipoPedido::MESA,
            ]);

            $mesa->update(['estado' => EstadoMesa::OCUPADA]);

            $this->audit($pedido, $actor, 'mesa_asignada', [
                'mesa_id' => $mesa->getKey(),
                'mesa_anterior_id' => $previousMesaId,
            ]);

            return $pedido->fresh(['mesa', 'detalles.producto', 'detalles.tanda']);
        });
    }

    /**
     * Separa productos y cantidades seleccionados de una cuenta abierta o en cobro
     * hacia una nueva cuenta independiente (Split Bill), sin volver a enviar nada
     * a cocina y conservando precios, masas, combos y notas originales.
     *
     * @param  array<int, int>  $cantidadesPorDetalle  Mapa [detalle_pedido_id => cantidad_a_mover]
     */
    public function splitOrder(
        Pedido $pedido,
        array $cantidadesPorDetalle,
        User $actor,
        ?string $nombreCliente = null,
    ): Pedido {
        if (! $actor->can('crear_pedido') && ! $actor->can('cobrar_pedido')) {
            throw new AuthorizationException('No tienes permiso para separar cuentas.');
        }

        return DB::transaction(function () use ($pedido, $cantidadesPorDetalle, $actor, $nombreCliente): Pedido {
            $pedido = $this->lockPedido($pedido);

            if (! $pedido->isUnpaid()) {
                throw ValidationException::withMessages([
                    'split' => 'Solo puedes separar una cuenta que aún no ha sido cobrada.',
                ]);
            }

            $detallesActivos = $pedido->detalles()
                ->with('detallePedidoNotas')
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $totalUnidadesCuenta = (int) $detallesActivos->sum('cantidad');
            if ($totalUnidadesCuenta < 2) {
                throw ValidationException::withMessages([
                    'split' => 'La cuenta necesita al menos 2 unidades activas para poder separarse.',
                ]);
            }

            $seleccion = [];
            $unidadesAMover = 0;

            foreach ($cantidadesPorDetalle as $detalleId => $cantidad) {
                $id = (int) $detalleId;
                $qty = (int) $cantidad;

                if ($qty <= 0) {
                    continue;
                }

                /** @var DetallePedido|null $detalle */
                $detalle = $detallesActivos->get($id);
                if (! $detalle) {
                    throw ValidationException::withMessages([
                        'split' => 'Uno de los productos seleccionados ya no está activo en la cuenta.',
                    ]);
                }

                if ($qty > (int) $detalle->cantidad) {
                    throw ValidationException::withMessages([
                        'split' => 'La cantidad a separar supera la cantidad disponible en la cuenta.',
                    ]);
                }

                $seleccion[$id] = $qty;
                $unidadesAMover += $qty;
            }

            if ($unidadesAMover < 1) {
                throw ValidationException::withMessages([
                    'split' => 'Selecciona al menos un producto para pasar a la nueva cuenta.',
                ]);
            }

            if ($unidadesAMover >= $totalUnidadesCuenta) {
                throw ValidationException::withMessages([
                    'split' => 'Debes dejar al menos un producto en la cuenta original.',
                ]);
            }

            // Verificar descuento fijo en dólares antes de mover líneas para no dejar saldo <= 0
            $subtotalMovido = 0.0;
            foreach ($seleccion as $id => $qty) {
                /** @var DetallePedido $d */
                $d = $detallesActivos->get($id);
                $subtotalMovido = round($subtotalMovido + ((float) $d->precio_unitario * $qty), 2);
            }
            $subtotalRestante = round($pedido->subtotal() - $subtotalMovido, 2);

            if ($pedido->descuento_tipo === 'MONTO' && (float) $pedido->descuento_monto > 0.0) {
                $descFijo = round((float) $pedido->descuento_monto, 2);
                if ($descFijo >= $subtotalRestante) {
                    throw ValidationException::withMessages([
                        'split' => 'El descuento fijo actual ($'.number_format($descFijo, 2).') supera el saldo que quedaría en esta cuenta ($'.number_format($subtotalRestante, 2).'). Quita o ajusta el descuento antes de separar.',
                    ]);
                }
            }

            $establecimientoId = (int) $pedido->establecimiento_id;
            $codigoCorto = $this->pedidoNumberService->nextShortCode($establecimientoId);
            $heredarDescPorcentaje = $pedido->descuento_tipo === 'PORCENTAJE' && (float) $pedido->descuento_valor > 0.0;

            $nuevoPedido = Pedido::create([
                'numero_seguimiento' => $this->pedidoNumberService->nextTracking(),
                'tipo_pedido' => $pedido->tipo_pedido,
                'mesa_id' => $pedido->mesa_id,
                'pedido_origen_id' => $pedido->getKey(),
                'nombre_cliente' => $this->normalizarNombreCliente($nombreCliente),
                'comentario_cocina' => $pedido->comentario_cocina,
                'establecimiento_id' => $establecimientoId,
                'usuario_id' => $pedido->usuario_id ?? $actor->getKey(),
                'origen_pedido' => $pedido->origen_pedido ?? OrigenPedido::CAJA,
                'codigo_corto' => $codigoCorto,
                'fecha_codigo' => now()->toDateString(),
                'estado_comercial' => $pedido->estado_comercial,
                'descuento_tipo' => $heredarDescPorcentaje ? 'PORCENTAJE' : null,
                'descuento_valor' => $heredarDescPorcentaje ? $pedido->descuento_valor : 0,
                'descuento_monto' => 0,
                'descuento_motivo' => $heredarDescPorcentaje ? $pedido->descuento_motivo : null,
                'descuento_aplicado_por_id' => $heredarDescPorcentaje ? $pedido->descuento_aplicado_por_id : null,
                'propina_activa' => (bool) $pedido->propina_activa,
                'propina_porcentaje' => (float) $pedido->propina_porcentaje,
                'propina_monto' => 0,
            ]);

            $resumenMovido = [];

            foreach ($seleccion as $id => $qty) {
                /** @var DetallePedido $detalle */
                $detalle = $detallesActivos->get($id);
                $nombreItem = $detalle->combo?->nombre ?? $detalle->producto?->nombre ?? 'Producto';

                if ($qty === (int) $detalle->cantidad) {
                    $detalle->update([
                        'pedido_id' => $nuevoPedido->getKey(),
                    ]);
                } else {
                    $detalle->update([
                        'cantidad' => (int) $detalle->cantidad - $qty,
                    ]);

                    $clon = DetallePedido::create([
                        'pedido_id' => $nuevoPedido->getKey(),
                        'tanda_id' => $detalle->tanda_id,
                        'estado_linea' => EstadoLineaPedido::ACTIVA,
                        'producto_id' => $detalle->producto_id,
                        'combo_id' => $detalle->combo_id,
                        'cantidad' => $qty,
                        'precio_unitario' => $detalle->precio_unitario,
                        'seleccion_combo' => $detalle->seleccion_combo,
                        'configuracion_producto' => $detalle->configuracion_producto,
                    ]);

                    foreach ($detalle->detallePedidoNotas as $nota) {
                        $clon->detallePedidoNotas()->create([
                            'nota_cocina_id' => $nota->nota_cocina_id,
                        ]);
                    }
                }

                $resumenMovido[] = [
                    'detalle_origen_id' => $id,
                    'item' => $nombreItem,
                    'cantidad' => $qty,
                    'precio_unitario' => (float) $detalle->precio_unitario,
                ];
            }

            $this->recalcularTotalesComerciales($pedido);
            $this->recalcularTotalesComerciales($nuevoPedido);

            if ($pedido->mesa_id) {
                $pedido->mesa()->update(['estado' => EstadoMesa::OCUPADA]);
            }

            $auditPayload = [
                'pedido_origen_id' => $pedido->getKey(),
                'pedido_destino_id' => $nuevoPedido->getKey(),
                'codigo_origen' => $pedido->codigo_corto,
                'codigo_destino' => $nuevoPedido->codigo_corto,
                'items_movidos' => $resumenMovido,
                'total_origen' => $pedido->fresh()->total(),
                'total_destino' => $nuevoPedido->fresh()->total(),
            ];

            $this->audit($pedido, $actor, 'cuenta_separada', $auditPayload);
            $this->audit($nuevoPedido, $actor, 'cuenta_creada_por_separacion', $auditPayload);

            return $nuevoPedido->fresh(['mesa', 'detalles.producto', 'detalles.combo', 'detalles.tanda']);
        });
    }

    private function recalcularTotalesComerciales(Pedido $pedido): void
    {
        $pedido->unsetRelation('detalles');
        $subtotal = $pedido->subtotal();

        $descuentoMonto = 0.0;
        if ($pedido->descuento_tipo === 'PORCENTAJE' && (float) $pedido->descuento_valor > 0.0) {
            $descuentoMonto = round($subtotal * ((float) $pedido->descuento_valor / 100.0), 2);
            if ($descuentoMonto >= $subtotal && $subtotal > 0.01) {
                $descuentoMonto = round($subtotal - 0.01, 2);
            }
        } elseif ($pedido->descuento_tipo === 'MONTO' && (float) $pedido->descuento_valor > 0.0) {
            $descuentoMonto = round(min((float) $pedido->descuento_valor, max(0.0, $subtotal - 0.01)), 2);
        }

        $consumoNeto = round(max(0.0, $subtotal - $descuentoMonto), 2);
        $propinaActiva = (bool) $pedido->propina_activa && (float) $pedido->propina_porcentaje > 0.0;
        $propinaMonto = $propinaActiva
            ? round($consumoNeto * ((float) $pedido->propina_porcentaje / 100.0), 2)
            : 0.0;

        $pedido->update([
            'descuento_monto' => $descuentoMonto,
            'propina_monto' => $propinaMonto,
        ]);
    }

    public function cancelOrder(Pedido $pedido, User $actor, string $motivo = 'Anulación del pedido'): Pedido
    {
        if (! $actor->can('cancelar_pedido')) {
            throw new AuthorizationException('No tienes permiso para cancelar pedidos.');
        }

        return DB::transaction(function () use ($pedido, $actor, $motivo): Pedido {
            $pedido = $this->lockPedido($pedido);

            if (! $pedido->estado_comercial->isPayable()) {
                throw ValidationException::withMessages([
                    'pedido' => 'Solo puedes cancelar pedidos que todavía no fueron cobrados.',
                ]);
            }

            $pedido->update(['estado_comercial' => EstadoComercialPedido::CANCELADO]);

            if ($pedido->mesa_id) {
                $pedido->mesa()->first()?->liberarSiSinPedidosActivos($pedido->getKey());
            }

            $this->audit($pedido, $actor, 'pedido_cancelado', [
                'motivo' => $motivo,
                'origen_pedido' => $pedido->origen_pedido?->value,
                'codigo_corto' => $pedido->codigo_corto,
            ]);

            return $pedido->fresh(['mesa']);
        });
    }

    public function cancelSentLine(
        DetallePedido $detalle,
        User $actor,
        string $motivo = 'Anulación desde Punto de Venta',
        ?User $autorizador = null,
    ): ?TrabajoImpresion {
        return $this->adjustSentLine($detalle, (int) $detalle->cantidad, $actor, $motivo, $autorizador);
    }

    /**
     * Permite reducir unidades (-1) o anular por completo una línea ya enviada a
     * comanda mientras el pedido sigue ABIERTO. Solo puede autorizarlo un
     * administrador (por sesión directa o PIN de administrador). Al pasar a cobro
     * (PENDIENTE_COBRO) o cerrarse, se bloquea cualquier edición/eliminación.
     */
    public function adjustSentLine(
        DetallePedido $detalle,
        int $cantidadQuitar,
        User $actor,
        string $motivo,
        ?User $autorizador = null,
    ): ?TrabajoImpresion {
        $aprobador = $autorizador ?? $actor;

        if (! $aprobador->can('cancelar_pedido')) {
            throw new AuthorizationException('Solo un administrador puede modificar o eliminar productos ya enviados a cocina.');
        }

        $motivoLimpio = trim($motivo);
        if (mb_strlen($motivoLimpio) < 3) {
            throw ValidationException::withMessages([
                'motivo' => 'Ingresa el motivo para quitar o modificar este producto (mínimo 3 caracteres).',
            ]);
        }

        if ($cantidadQuitar < 1) {
            throw ValidationException::withMessages([
                'cantidad' => 'La cantidad a quitar debe ser al menos 1.',
            ]);
        }

        $job = DB::transaction(function () use ($detalle, $cantidadQuitar, $actor, $aprobador, $motivoLimpio): TrabajoImpresion {
            $detalle = DetallePedido::query()
                ->with(['producto.categoria.parent', 'combo'])
                ->lockForUpdate()
                ->findOrFail($detalle->getKey());

            $pedido = Pedido::query()
                ->lockForUpdate()
                ->findOrFail($detalle->pedido_id);

            if ($pedido->estado_comercial !== EstadoComercialPedido::ABIERTO) {
                throw ValidationException::withMessages([
                    'pedido' => 'No puedes editar ni eliminar productos porque el pedido ya pasó a cobro o fue cerrado.',
                ]);
            }

            if ($detalle->tanda_id === null || ! $detalle->isActive()) {
                throw ValidationException::withMessages([
                    'detalle' => 'Solo puedes anular o reducir productos activos que ya fueron enviados a cocina.',
                ]);
            }

            $cantidadOriginal = (int) $detalle->cantidad;
            $anulada = min($cantidadQuitar, $cantidadOriginal);
            $restante = $cantidadOriginal - $anulada;

            if ($restante <= 0) {
                $detalle->update([
                    'estado_linea' => EstadoLineaPedido::CANCELADA,
                    'cancelada_por_id' => $aprobador->getKey(),
                    'cancelada_at' => now(),
                    'motivo_cancelacion' => $motivoLimpio,
                ]);
            } else {
                $detalle->update([
                    'cantidad' => $restante,
                ]);
            }

            $job = $this->comandaDispatcher->dispatchCancellation(
                $pedido,
                $detalle,
                $anulada,
                $motivoLimpio,
                $aprobador,
            );

            $this->audit($pedido, $actor, $restante <= 0 ? 'detalle_pedido_anulado' : 'detalle_pedido_reducido', [
                'detalle_id' => $detalle->getKey(),
                'producto' => $detalle->combo?->nombre ?? $detalle->producto?->nombre,
                'cantidad_anulada' => $anulada,
                'cantidad_restante' => $restante,
                'motivo' => $motivoLimpio,
                'trabajo_anulacion_id' => $job->getKey(),
                'autorizado_por_id' => $aprobador->getKey(),
                'autorizado_por_nombre' => $aprobador->nombre,
            ]);

            return $job;
        });

        if ($job->estado === EstadoImpresion::PENDIENTE) {
            ProcessPrintJob::dispatch($job->getKey())->afterCommit();
        }

        return $job;
    }

    /**
     * Modifica el precio unitario de una línea específica dentro de un pedido sin cobrar.
     * Solo un administrador puede autorizarlo (sesión directa o PIN de administrador).
     * No modifica el precio base del catálogo de productos.
     */
    public function overrideLinePrice(
        DetallePedido $detalle,
        float $nuevoPrecio,
        User $actor,
        string $motivo,
        ?User $autorizador = null,
    ): DetallePedido {
        $aprobador = $autorizador ?? $actor;

        if (! $aprobador->can('cambiar_precio_pedido')) {
            throw new AuthorizationException('Solo un administrador puede cambiar el precio de un producto en el pedido.');
        }

        $motivoLimpio = trim($motivo);
        if (mb_strlen($motivoLimpio) < 3) {
            throw ValidationException::withMessages([
                'motivo' => 'Ingresa el motivo del cambio de precio (mínimo 3 caracteres).',
            ]);
        }

        if ($nuevoPrecio <= 0) {
            throw ValidationException::withMessages([
                'precio' => 'El nuevo precio debe ser mayor a $0.00.',
            ]);
        }

        return DB::transaction(function () use ($detalle, $nuevoPrecio, $actor, $aprobador, $motivoLimpio): DetallePedido {
            $detalle = DetallePedido::query()
                ->with(['producto', 'combo'])
                ->lockForUpdate()
                ->findOrFail($detalle->getKey());

            $pedido = Pedido::query()
                ->where('establecimiento_id', $this->establishmentId())
                ->lockForUpdate()
                ->findOrFail($detalle->pedido_id);

            if ($pedido->estado_comercial !== EstadoComercialPedido::ABIERTO) {
                throw ValidationException::withMessages([
                    'pedido' => 'No puedes cambiar precios porque el pedido ya pasó a cobro o fue cerrado.',
                ]);
            }

            if (! $detalle->isActive()) {
                throw ValidationException::withMessages([
                    'detalle' => 'Solo puedes cambiar el precio de una línea activa.',
                ]);
            }

            $precioAnterior = round((float) $detalle->precio_unitario, 2);
            $precioFormateado = number_format(round($nuevoPrecio, 2), 2, '.', '');

            $detalle->update([
                'precio_unitario' => $precioFormateado,
            ]);

            // Si el pedido ya tenía descuento, recalcular el monto de descuento contra el nuevo subtotal.
            $pedido->unsetRelation('detalles');
            $nuevoSubtotal = $pedido->subtotal();
            if ($pedido->descuento_tipo !== null && (float) $pedido->descuento_valor > 0) {
                $nuevoDescuento = $pedido->descuento_tipo === 'PORCENTAJE'
                    ? round($nuevoSubtotal * ((float) $pedido->descuento_valor / 100.0), 2)
                    : min($nuevoSubtotal, round((float) $pedido->descuento_valor, 2));

                $pedido->update([
                    'descuento_monto' => min($nuevoSubtotal, $nuevoDescuento),
                ]);
            }

            $this->audit($pedido, $actor, 'detalle_precio_modificado', [
                'detalle_id' => $detalle->getKey(),
                'producto' => $detalle->combo?->nombre ?? $detalle->producto?->nombre,
                'precio_anterior' => $precioAnterior,
                'precio_nuevo' => round($nuevoPrecio, 2),
                'motivo' => $motivoLimpio,
                'autorizado_por_id' => $aprobador->getKey(),
                'autorizado_por_nombre' => $aprobador->nombre,
            ]);

            return $detalle->fresh(['producto', 'combo']);
        });
    }

    /**
     * Aplica un descuento a todo el pedido (por porcentaje o monto fijo) con motivo
     * obligatorio. Solo un administrador puede autorizarlo (sesión directa o PIN).
     */
    public function applyDiscount(
        Pedido $pedido,
        string $tipo,
        float $valor,
        string $motivo,
        User $actor,
        ?User $autorizador = null,
    ): Pedido {
        $aprobador = $autorizador ?? $actor;

        if (! $aprobador->can('aplicar_descuento')) {
            throw new AuthorizationException('Solo un administrador puede aplicar descuentos al pedido.');
        }

        $tipoNorm = strtoupper(trim($tipo));
        if (! in_array($tipoNorm, ['PORCENTAJE', 'MONTO'], true)) {
            throw ValidationException::withMessages([
                'descuento' => 'Tipo de descuento no válido. Usa PORCENTAJE o MONTO.',
            ]);
        }

        $motivoLimpio = trim($motivo);
        if (mb_strlen($motivoLimpio) < 3) {
            throw ValidationException::withMessages([
                'descuento_motivo' => 'Ingresa el motivo del descuento (mínimo 3 caracteres).',
            ]);
        }

        if ($valor <= 0) {
            throw ValidationException::withMessages([
                'descuento_valor' => 'El valor del descuento debe ser mayor a 0.',
            ]);
        }

        if ($tipoNorm === 'PORCENTAJE' && $valor >= 100) {
            throw ValidationException::withMessages([
                'descuento_valor' => 'El porcentaje de descuento debe ser menor al 100% para emitir el DTE.',
            ]);
        }

        return DB::transaction(function () use ($pedido, $tipoNorm, $valor, $motivoLimpio, $actor, $aprobador): Pedido {
            $pedido = Pedido::query()
                ->where('establecimiento_id', $this->establishmentId())
                ->lockForUpdate()
                ->findOrFail($pedido->getKey());

            if (! $pedido->isUnpaid()) {
                throw ValidationException::withMessages([
                    'descuento' => 'No puedes aplicar descuento a un pedido ya cobrado o cerrado.',
                ]);
            }

            $subtotal = $pedido->subtotal();
            if ($subtotal <= 0.0) {
                throw ValidationException::withMessages([
                    'descuento' => 'Agrega productos antes de aplicar un descuento.',
                ]);
            }

            if ($tipoNorm === 'MONTO' && round($valor, 2) > $subtotal) {
                throw ValidationException::withMessages([
                    'descuento_valor' => 'El descuento no puede superar el subtotal del pedido ($'.number_format($subtotal, 2).').',
                ]);
            }

            $monto = $tipoNorm === 'PORCENTAJE'
                ? round($subtotal * ($valor / 100.0), 2)
                : round($valor, 2);

            if (round($subtotal - $monto, 2) < 0.01) {
                throw ValidationException::withMessages([
                    'descuento_valor' => 'El descuento debe dejar un total mínimo de $0.01 para facturación electrónica.',
                ]);
            }

            $pedido->update([
                'descuento_tipo' => $tipoNorm,
                'descuento_valor' => round($valor, 2),
                'descuento_monto' => min($subtotal, $monto),
                'descuento_motivo' => $motivoLimpio,
                'descuento_aplicado_por_id' => $aprobador->getKey(),
            ]);

            $this->audit($pedido, $actor, 'pedido_descuento_aplicado', [
                'tipo' => $tipoNorm,
                'valor' => round($valor, 2),
                'monto' => min($subtotal, $monto),
                'subtotal' => $subtotal,
                'total_neto' => round(max(0.0, $subtotal - min($subtotal, $monto)), 2),
                'motivo' => $motivoLimpio,
                'autorizado_por_id' => $aprobador->getKey(),
                'autorizado_por_nombre' => $aprobador->nombre,
            ]);

            return $pedido->fresh(['mesa', 'detalles.producto', 'detalles.combo', 'detalles.tanda']);
        });
    }

    public function clearDiscount(Pedido $pedido, User $actor, ?User $autorizador = null): Pedido
    {
        $aprobador = $autorizador ?? $actor;

        if (! $aprobador->can('aplicar_descuento')) {
            throw new AuthorizationException('Solo un administrador puede quitar descuentos del pedido.');
        }

        return DB::transaction(function () use ($pedido, $actor, $aprobador): Pedido {
            $pedido = Pedido::query()
                ->where('establecimiento_id', $this->establishmentId())
                ->lockForUpdate()
                ->findOrFail($pedido->getKey());

            if (! $pedido->isUnpaid()) {
                throw ValidationException::withMessages([
                    'descuento' => 'No puedes quitar el descuento de un pedido ya cobrado o cerrado.',
                ]);
            }

            if ($pedido->descuento_tipo !== null || (float) $pedido->descuento_monto > 0) {
                $pedido->update([
                    'descuento_tipo' => null,
                    'descuento_valor' => 0,
                    'descuento_monto' => 0,
                    'descuento_motivo' => null,
                    'descuento_aplicado_por_id' => null,
                ]);

                $this->audit($pedido, $actor, 'pedido_descuento_removido', [
                    'autorizado_por_id' => $aprobador->getKey(),
                    'autorizado_por_nombre' => $aprobador->nombre,
                ]);
            }

            return $pedido->fresh(['mesa', 'detalles.producto', 'detalles.combo', 'detalles.tanda']);
        });
    }

    /**
     * Activa o retira la propina voluntaria (por defecto 10%) en un pedido sin cobrar.
     * Cualquier cajero puede quitarla o activarla con 1 toque (la propina es voluntaria por ley).
     */
    public function setTip(Pedido $pedido, bool $activa, User $actor, ?float $porcentaje = null): Pedido
    {
        if (! $actor->can('crear_pedido') && ! $actor->can('cobrar_pedido')) {
            throw new AuthorizationException('No tienes permiso para modificar la propina del pedido.');
        }

        return DB::transaction(function () use ($pedido, $activa, $actor, $porcentaje): Pedido {
            $pedido = Pedido::query()
                ->where('establecimiento_id', $this->establishmentId())
                ->lockForUpdate()
                ->findOrFail($pedido->getKey());

            if (! $pedido->isUnpaid()) {
                throw ValidationException::withMessages([
                    'propina' => 'No puedes modificar la propina de un pedido ya cobrado o cerrado.',
                ]);
            }

            $pctDefault = round((float) config('pos.propina_porcentaje_default', 10.0), 2);
            $pct = $activa ? round($porcentaje ?? $pctDefault, 2) : 0.0;

            if ($activa && ($pct <= 0.0 || $pct > 50.0)) {
                throw ValidationException::withMessages([
                    'propina' => 'El porcentaje de propina debe estar entre 1% y 50%.',
                ]);
            }

            $consumoNeto = $pedido->consumoNeto();
            $monto = $activa ? round($consumoNeto * ($pct / 100.0), 2) : 0.0;

            $pedido->update([
                'propina_activa' => $activa,
                'propina_porcentaje' => $pct,
                'propina_monto' => $monto,
            ]);

            $this->audit($pedido, $actor, 'pedido_propina_actualizada', [
                'propina_activa' => $activa,
                'propina_porcentaje' => $pct,
                'propina_monto' => $monto,
                'consumo_neto' => $consumoNeto,
                'total_con_propina' => round($consumoNeto + $monto, 2),
            ]);

            return $pedido->fresh(['mesa', 'detalles.producto', 'detalles.combo', 'detalles.tanda']);
        });
    }

    private function productConfiguration(Producto $producto, ?string $masa): ?array
    {
        if (! $producto->requiere_masa) {
            if ($masa !== null && trim($masa) !== '') {
                throw ValidationException::withMessages([
                    'masa' => 'Este producto no requiere selección de masa.',
                ]);
            }

            return null;
        }

        return $this->masaConfiguration($masa);
    }

    private function comboConfiguration(Combo $combo, array $selection, ?string $masa): ?array
    {
        $allowedProducts = $combo->opcionesCombo
            ->flatMap(fn ($option) => $option->productos)
            ->keyBy(fn (Producto $product): string => (string) $product->getKey());

        $massItems = collect($selection)
            ->flatMap(fn (array $group): array => $group['items'] ?? [])
            ->filter(fn (array $item): bool => (bool) $allowedProducts->get((string) ($item['producto_id'] ?? ''))?->requiere_masa);

        if ($massItems->isEmpty()) {
            if ($masa !== null && trim($masa) !== '') {
                throw ValidationException::withMessages([
                    'masa' => 'Este combo no requiere selección de masa.',
                ]);
            }

            return null;
        }

        $missingItemMass = $massItems->contains(fn (array $item): bool => ! data_get($item, 'masa.codigo'));

        if (! $missingItemMass) {
            if ($masa !== null && trim($masa) !== '') {
                throw ValidationException::withMessages([
                    'masa' => 'La masa se define por cada pupusa del combo.',
                ]);
            }

            return null;
        }

        // Compatibilidad con combos antiguos que todavía llegan con una masa global.
        return $this->masaConfiguration($masa);
    }

    private function masaConfiguration(?string $masa): array
    {
        $selected = MasaPupusa::tryFrom(strtoupper(trim((string) $masa)));

        if (! $selected) {
            throw ValidationException::withMessages([
                'masa' => 'Selecciona si la preparación será de maíz o de arroz.',
            ]);
        }

        return [
            'masa' => [
                'codigo' => $selected->value,
                'nombre' => $selected->label(),
            ],
        ];
    }

    private function sameConfiguration(?array $left, ?array $right): bool
    {
        return json_encode($left ?? [], JSON_UNESCAPED_UNICODE) === json_encode($right ?? [], JSON_UNESCAPED_UNICODE);
    }

    private function normalizarNombreCliente(?string $nombre): ?string
    {
        if ($nombre === null) {
            return null;
        }

        $nombre = preg_replace('/[\x00-\x1F\x7F]/u', '', $nombre) ?? '';
        $nombre = preg_replace('/\s+/u', ' ', $nombre) ?? '';
        $nombre = trim($nombre);

        if ($nombre === '') {
            return null;
        }

        if (mb_strlen($nombre) > 60) {
            throw ValidationException::withMessages([
                'nombre_cliente' => 'El nombre del cliente no puede superar los 60 caracteres.',
            ]);
        }

        return $nombre;
    }

    private function normalizarComentario(?string $texto, int $maxLength, string $field): ?string
    {
        if ($texto === null) {
            return null;
        }

        $limpio = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $texto) ?? '';
        $limpio = preg_replace('/\s+/u', ' ', $limpio) ?? '';
        $limpio = trim($limpio);

        if ($limpio === '') {
            return null;
        }

        if (mb_strlen($limpio) > $maxLength) {
            throw ValidationException::withMessages([
                $field => "El comentario no puede superar los {$maxLength} caracteres.",
            ]);
        }

        return $limpio;
    }

    private function lockPedido(Pedido $pedido): Pedido
    {
        return Pedido::query()
            ->where('establecimiento_id', $this->establishmentId())
            ->lockForUpdate()
            ->findOrFail($pedido->getKey());
    }

    private function ensureEditable(Pedido $pedido): void
    {
        if ($pedido->estado_comercial !== EstadoComercialPedido::ABIERTO) {
            throw ValidationException::withMessages([
                'pedido' => 'Este pedido ya fue enviado a caja o cobrado y no acepta cambios.',
            ]);
        }
    }

    private function establishmentId(): int
    {
        return $this->establishmentContext->id();
    }

    private function ensureActiveCashSession(int $establecimientoId): void
    {
        $sesion = SesionCaja::query()
            ->where('establecimiento_id', $establecimientoId)
            ->whereNull('fecha_cierre')
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (! $sesion) {
            throw ValidationException::withMessages([
                'sesion' => 'No hay una caja activa. Abre un turno antes de crear pedidos.',
            ]);
        }
    }

    private function audit(Pedido $pedido, User $actor, string $type, array $payload = []): void
    {
        $this->auditLogger->record($pedido, $actor, $type, $payload);
    }
}
