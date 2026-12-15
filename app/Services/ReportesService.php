<?php

namespace App\Services;

use App\Contracts\EstablishmentContextInterface;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\MetodoPago;
use App\Models\DetallePedido;
use App\Models\EventoAuditoria;
use App\Models\GastoCaja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\SesionCaja;
use App\Models\TandaPedido;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

class ReportesService
{
    public function __construct(
        private readonly EstablishmentContextInterface $establishmentContext,
    ) {}

    private function ensureAccessibleEstablishment(int $establecimientoId): void
    {
        if (! $this->establishmentContext->canAccess($establecimientoId)) {
            abort(403, 'No tienes acceso a este establecimiento.');
        }
    }

    private function resolveEstablecimientoIds(?int $establecimientoId): array
    {
        if ($establecimientoId !== null) {
            $this->ensureAccessibleEstablishment($establecimientoId);

            return [$establecimientoId];
        }

        return $this->establishmentContext->accessible()->pluck('id')->all();
    }

    // ── Ventas ───────────────────────────────────────────────

    public function ventasResumen(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): array
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $result = DetallePedido::query()
            ->where('detalles_pedido.estado_linea', EstadoLineaPedido::ACTIVA->value)
            ->whereHas('pedido', function (Builder $q) use ($desde, $hasta, $ids) {
                $q->whereIn('pedidos.estado_comercial', [
                    EstadoComercialPedido::COBRADO->value,
                    EstadoComercialPedido::CERRADO->value,
                ])
                    ->whereBetween('pedidos.created_at', [$desde, $hasta])
                    ->whereIn('pedidos.establecimiento_id', $ids);
            })
            ->selectRaw('SUM(detalles_pedido.precio_unitario * detalles_pedido.cantidad) as total_ventas, COUNT(DISTINCT detalles_pedido.pedido_id) as cantidad_pedidos')
            ->first();

        $totalesPedido = Pedido::query()
            ->whereIn('estado_comercial', [
                EstadoComercialPedido::COBRADO->value,
                EstadoComercialPedido::CERRADO->value,
            ])
            ->whereBetween('created_at', [$desde, $hasta])
            ->whereIn('establecimiento_id', $ids)
            ->selectRaw('COALESCE(SUM(descuento_monto), 0) as total_descuentos, COALESCE(SUM(propina_monto), 0) as total_propinas')
            ->first();

        $ventasBrutas = round((float) ($result->total_ventas ?? 0), 2);
        $totalDescuentos = round((float) ($totalesPedido->total_descuentos ?? 0), 2);
        $totalPropinas = round((float) ($totalesPedido->total_propinas ?? 0), 2);
        $total = round(max(0, $ventasBrutas - $totalDescuentos), 2);
        $cantidad = (int) ($result->cantidad_pedidos ?? 0);

        return [
            'ventas_brutas' => $ventasBrutas,
            'total_descuentos' => $totalDescuentos,
            'total_propinas' => $totalPropinas,
            'total_ventas' => $total,
            'total_cobrado' => round($total + $totalPropinas, 2),
            'cantidad_pedidos' => $cantidad,
            // Intencional (Art. 49 Ley IVA): ticket_promedio mide ventas netas sin propina.
            'ticket_promedio' => $cantidad > 0 ? round($total / $cantidad, 2) : 0.0,
        ];
    }

    public function ventasPorMetodoPago(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): SupportCollection
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $totales = Pago::query()
            ->whereHas('pedido', function (Builder $q) use ($desde, $hasta, $ids) {
                $q->whereIn('pedidos.estado_comercial', [
                    EstadoComercialPedido::COBRADO->value,
                    EstadoComercialPedido::CERRADO->value,
                ])
                    ->whereBetween('pedidos.created_at', [$desde, $hasta])
                    ->whereIn('pedidos.establecimiento_id', $ids);
            })
            ->selectRaw('metodo_pago, SUM(COALESCE(monto_recibido, 0) - COALESCE(cambio_devuelto, 0)) as total')
            ->groupBy('metodo_pago')
            ->pluck('total', 'metodo_pago');

        $granTotal = $totales->sum();

        return collect(MetodoPago::cases())->map(function (MetodoPago $metodo) use ($totales, $granTotal) {
            $total = (float) ($totales[$metodo->value] ?? 0);

            return [
                'metodo_pago' => $metodo->value,
                'total' => $total,
                'porcentaje' => $granTotal > 0 ? round($total / $granTotal * 100, 1) : 0.0,
            ];
        });
    }

    public function topProductos(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null, int $limit = 10): SupportCollection
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $applyFilters = function (Builder $q) use ($desde, $hasta, $ids) {
            return $q
                ->where('detalles_pedido.estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->whereHas('pedido', function (Builder $q) use ($desde, $hasta, $ids) {
                    $q->whereIn('pedidos.estado_comercial', [
                        EstadoComercialPedido::COBRADO->value,
                        EstadoComercialPedido::CERRADO->value,
                    ])
                        ->whereBetween('pedidos.created_at', [$desde, $hasta])
                        ->whereIn('pedidos.establecimiento_id', $ids);
                });
        };

        $productos = $applyFilters(DetallePedido::query())
            ->whereNotNull('detalles_pedido.producto_id')
            ->join('productos', 'productos.id', '=', 'detalles_pedido.producto_id')
            ->groupBy('detalles_pedido.producto_id', 'productos.nombre')
            ->selectRaw('productos.nombre as nombre, SUM(detalles_pedido.cantidad) as cantidad_vendida, SUM(detalles_pedido.precio_unitario * detalles_pedido.cantidad) as monto_total, false as es_combo')
            ->get()
            ->toBase();

        $combos = $applyFilters(DetallePedido::query())
            ->whereNotNull('detalles_pedido.combo_id')
            ->join('combos', 'combos.id', '=', 'detalles_pedido.combo_id')
            ->groupBy('detalles_pedido.combo_id', 'combos.nombre')
            ->selectRaw('combos.nombre as nombre, SUM(detalles_pedido.cantidad) as cantidad_vendida, SUM(detalles_pedido.precio_unitario * detalles_pedido.cantidad) as monto_total, true as es_combo')
            ->get()
            ->toBase();

        return $productos->merge($combos)
            ->sortByDesc('monto_total')
            ->take($limit)
            ->values();
    }

    public function ventasPorSucursal(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): Collection
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $descuentosPorSucursal = Pedido::query()
            ->whereIn('estado_comercial', [
                EstadoComercialPedido::COBRADO->value,
                EstadoComercialPedido::CERRADO->value,
            ])
            ->whereBetween('created_at', [$desde, $hasta])
            ->whereIn('establecimiento_id', $ids)
            ->groupBy('establecimiento_id')
            ->selectRaw('establecimiento_id, SUM(COALESCE(descuento_monto, 0)) as total_descuento')
            ->pluck('total_descuento', 'establecimiento_id');

        $rows = DetallePedido::query()
            ->join('pedidos', 'pedidos.id', '=', 'detalles_pedido.pedido_id')
            ->join('establecimientos', 'establecimientos.id', '=', 'pedidos.establecimiento_id')
            ->where('detalles_pedido.estado_linea', EstadoLineaPedido::ACTIVA->value)
            ->whereIn('pedidos.estado_comercial', [
                EstadoComercialPedido::COBRADO->value,
                EstadoComercialPedido::CERRADO->value,
            ])
            ->whereBetween('pedidos.created_at', [$desde, $hasta])
            ->whereIn('pedidos.establecimiento_id', $ids)
            ->groupBy('pedidos.establecimiento_id', 'establecimientos.nombre')
            ->selectRaw('pedidos.establecimiento_id, establecimientos.nombre, SUM(detalles_pedido.precio_unitario * detalles_pedido.cantidad) as total')
            ->get();

        return $rows->each(function ($row) use ($descuentosPorSucursal): void {
            $descuento = (float) ($descuentosPorSucursal[$row->establecimiento_id] ?? 0);
            $row->total = round(max(0, (float) $row->total - $descuento), 2);
        });
    }

    public function resumenFinanciero(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): array
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $resumen = $this->ventasResumen($desde, $hasta, $establecimientoId);
        $metodos = $this->ventasPorMetodoPago($desde, $hasta, $establecimientoId)->keyBy('metodo_pago');

        $ventasEfectivo = round((float) ($metodos[MetodoPago::EFECTIVO->value]['total'] ?? 0), 2);
        $ventasTarjeta = round((float) ($metodos[MetodoPago::TARJETA->value]['total'] ?? 0), 2);

        $pedidosAnulados = Pedido::query()
            ->where('estado_comercial', EstadoComercialPedido::CANCELADO->value)
            ->whereBetween('created_at', [$desde, $hasta])
            ->whereIn('establecimiento_id', $ids)
            ->count();

        $sesiones = $this->sesionesCerradas($desde, $hasta, $establecimientoId);

        $sesionesAbiertas = SesionCaja::query()
            ->whereNull('fecha_cierre')
            ->whereBetween('fecha_apertura', [$desde, $hasta])
            ->whereIn('establecimiento_id', $ids)
            ->get(['id', 'monto_inicial']);

        $totalFondoInicial = round(
            (float) $sesiones->sum('monto_inicial') + (float) $sesionesAbiertas->sum('monto_inicial'),
            2,
        );
        $totalEfectivoEsperado = round((float) $sesiones->sum('efectivo_esperado'), 2);
        $totalEfectivoContado = round((float) $sesiones->sum('efectivo_contado'), 2);
        $totalDiferencia = round((float) $sesiones->sum('diferencia'), 2);

        $gastosModels = GastoCaja::query()
            ->whereIn('establecimiento_id', $ids)
            ->where(function (Builder $q) use ($desde, $hasta): void {
                $q->whereHas('sesionCaja', function (Builder $sq) use ($desde, $hasta): void {
                    $sq->whereNotNull('fecha_cierre')
                        ->whereBetween('fecha_cierre', [$desde, $hasta]);
                })->orWhere(function (Builder $oq) use ($desde, $hasta): void {
                    $oq->whereHas('sesionCaja', fn (Builder $sq) => $sq->whereNull('fecha_cierre'))
                        ->whereBetween('created_at', [$desde, $hasta]);
                });
            })
            ->with(['usuario', 'sesionCaja.establecimiento'])
            ->orderByDesc('created_at')
            ->get();

        $totalGastos = round((float) $gastosModels->sum('monto'), 2);

        $gastos = $gastosModels
            ->map(fn (GastoCaja $gasto): array => [
                'id' => $gasto->getKey(),
                'sesion_caja_id' => $gasto->sesion_caja_id,
                'fecha' => ($gasto->sesionCaja?->fecha_cierre ?? $gasto->created_at)?->format('d/m/Y H:i') ?? '-',
                'concepto' => $gasto->concepto,
                'monto' => round((float) $gasto->monto, 2),
                'usuario' => $gasto->usuario?->nombre ?? '-',
                'sucursal' => $gasto->sesionCaja?->establecimiento?->nombre ?? '-',
            ])
            ->values()
            ->all();

        return [
            'ventas_brutas' => $resumen['ventas_brutas'],
            'total_descuentos' => $resumen['total_descuentos'],
            'total_propinas' => $resumen['total_propinas'],
            'ventas_netas' => $resumen['total_ventas'],
            'total_cobrado' => $resumen['total_cobrado'],
            'ventas_efectivo' => $ventasEfectivo,
            'ventas_tarjeta' => $ventasTarjeta,
            'cantidad_pedidos' => $resumen['cantidad_pedidos'],
            'ticket_promedio' => $resumen['ticket_promedio'],
            'pedidos_anulados' => $pedidosAnulados,
            'sesiones_cerradas' => $sesiones->count(),
            'total_fondo_inicial' => $totalFondoInicial,
            'total_gastos' => $totalGastos,
            'total_efectivo_esperado' => $totalEfectivoEsperado,
            'total_efectivo_contado' => $totalEfectivoContado,
            'total_diferencia' => $totalDiferencia,
            'efectivo_neto_periodo' => round($ventasEfectivo - $totalGastos, 2),
            'efectivo_mas_caja' => round($totalFondoInicial + $ventasEfectivo - $totalGastos, 2),
            'gastos' => $gastos,
        ];
    }

    /**
     * Resumen financiero exacto acotado a una sesión de caja específica (abierta o cerrada).
     * Evita mezclar turnos cuando hay dos turnos el mismo día o un turno cruza medianoche.
     */
    public function resumenFinancieroPorSesion(SesionCaja $sesion): array
    {
        $this->ensureAccessibleEstablishment((int) $sesion->establecimiento_id);

        $sesion->loadMissing(['establecimiento', 'usuarioApertura', 'usuarioCierre', 'gastos.usuario']);

        $pagos = Pago::query()
            ->where('sesion_caja_id', $sesion->getKey())
            ->get(['pedido_id', 'metodo_pago', 'monto_recibido', 'cambio_devuelto']);

        $ventasEfectivo = 0.0;
        $ventasTarjeta = 0.0;

        foreach ($pagos as $pago) {
            $neto = (float) ($pago->monto_recibido ?? 0) - (float) ($pago->cambio_devuelto ?? 0);
            if ($pago->metodo_pago === MetodoPago::EFECTIVO) {
                $ventasEfectivo += $neto;
            } else {
                $ventasTarjeta += $neto;
            }
        }

        $ventasEfectivo = round($ventasEfectivo, 2);
        $ventasTarjeta = round($ventasTarjeta, 2);
        $pedidoIds = $pagos->pluck('pedido_id')->filter()->unique()->values()->all();

        $ventasBrutas = 0.0;
        $totalDescuentos = 0.0;
        $totalPropinas = 0.0;
        $cantidadPedidos = count($pedidoIds);

        if ($pedidoIds !== []) {
            $ventasBrutas = round((float) DetallePedido::query()
                ->whereIn('pedido_id', $pedidoIds)
                ->where('estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->selectRaw('COALESCE(SUM(precio_unitario * cantidad), 0) as total')
                ->value('total'), 2);

            $totalesPedido = Pedido::query()
                ->whereIn('id', $pedidoIds)
                ->selectRaw('COALESCE(SUM(descuento_monto), 0) as total_descuentos, COALESCE(SUM(propina_monto), 0) as total_propinas')
                ->first();

            $totalDescuentos = round((float) ($totalesPedido->total_descuentos ?? 0), 2);
            $totalPropinas = round((float) ($totalesPedido->total_propinas ?? 0), 2);
        }

        $ventasNetas = round(max(0.0, $ventasBrutas - $totalDescuentos), 2);
        $fondoInicial = round((float) $sesion->monto_inicial, 2);
        $totalGastos = round((float) $sesion->gastos->sum('monto'), 2);
        $esperado = $sesion->fecha_cierre !== null
            ? round((float) $sesion->efectivo_esperado, 2)
            : round($fondoInicial + $ventasEfectivo - $totalGastos, 2);
        $contado = $sesion->fecha_cierre !== null ? round((float) $sesion->efectivo_contado, 2) : 0.0;
        $diferencia = $sesion->fecha_cierre !== null ? round((float) $sesion->diferencia, 2) : 0.0;

        $gastos = $sesion->gastos
            ->sortByDesc('created_at')
            ->map(fn (GastoCaja $gasto): array => [
                'id' => $gasto->getKey(),
                'sesion_caja_id' => $gasto->sesion_caja_id,
                'fecha' => ($gasto->created_at ?? $sesion->fecha_cierre)?->format('d/m/Y H:i') ?? '-',
                'concepto' => $gasto->concepto,
                'monto' => round((float) $gasto->monto, 2),
                'usuario' => $gasto->usuario?->nombre ?? '-',
                'sucursal' => $sesion->establecimiento?->nombre ?? '-',
            ])
            ->values()
            ->all();

        $granTotalMetodos = $ventasEfectivo + $ventasTarjeta;
        $metodosPago = collect(MetodoPago::cases())->map(function (MetodoPago $metodo) use ($ventasEfectivo, $ventasTarjeta, $granTotalMetodos): array {
            $total = $metodo === MetodoPago::EFECTIVO ? $ventasEfectivo : $ventasTarjeta;

            return [
                'metodo_pago' => $metodo->value,
                'total' => $total,
                'porcentaje' => $granTotalMetodos > 0 ? round($total / $granTotalMetodos * 100, 1) : 0.0,
            ];
        })->all();

        $topProductos = [];
        if ($pedidoIds !== []) {
            $prods = DetallePedido::query()
                ->whereIn('detalles_pedido.pedido_id', $pedidoIds)
                ->where('detalles_pedido.estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->whereNotNull('detalles_pedido.producto_id')
                ->join('productos', 'productos.id', '=', 'detalles_pedido.producto_id')
                ->groupBy('detalles_pedido.producto_id', 'productos.nombre')
                ->selectRaw('productos.nombre as nombre, SUM(detalles_pedido.cantidad) as cantidad_vendida, SUM(detalles_pedido.precio_unitario * detalles_pedido.cantidad) as monto_total, false as es_combo')
                ->get()
                ->toBase();

            $combos = DetallePedido::query()
                ->whereIn('detalles_pedido.pedido_id', $pedidoIds)
                ->where('detalles_pedido.estado_linea', EstadoLineaPedido::ACTIVA->value)
                ->whereNotNull('detalles_pedido.combo_id')
                ->join('combos', 'combos.id', '=', 'detalles_pedido.combo_id')
                ->groupBy('detalles_pedido.combo_id', 'combos.nombre')
                ->selectRaw('combos.nombre as nombre, SUM(detalles_pedido.cantidad) as cantidad_vendida, SUM(detalles_pedido.precio_unitario * detalles_pedido.cantidad) as monto_total, true as es_combo')
                ->get()
                ->toBase();

            $topProductos = $prods->merge($combos)
                ->sortByDesc('monto_total')
                ->take(15)
                ->values()
                ->toArray();
        }

        return [
            'financiero' => [
                'ventas_brutas' => $ventasBrutas,
                'total_descuentos' => $totalDescuentos,
                'total_propinas' => $totalPropinas,
                'ventas_netas' => $ventasNetas,
                'total_cobrado' => round($ventasNetas + $totalPropinas, 2),
                'ventas_efectivo' => $ventasEfectivo,
                'ventas_tarjeta' => $ventasTarjeta,
                'cantidad_pedidos' => $cantidadPedidos,
                'ticket_promedio' => $cantidadPedidos > 0 ? round($ventasNetas / $cantidadPedidos, 2) : 0.0,
                'pedidos_anulados' => 0,
                'sesiones_cerradas' => $sesion->fecha_cierre !== null ? 1 : 0,
                'total_fondo_inicial' => $fondoInicial,
                'total_gastos' => $totalGastos,
                'total_efectivo_esperado' => $esperado,
                'total_efectivo_contado' => $contado,
                'total_diferencia' => $diferencia,
                'efectivo_neto_periodo' => round($ventasEfectivo - $totalGastos, 2),
                'efectivo_mas_caja' => round($fondoInicial + $ventasEfectivo - $totalGastos, 2),
                'gastos' => $gastos,
            ],
            'metodos_pago' => $metodosPago,
            'top_productos' => $topProductos,
        ];
    }

    // ── Caja ─────────────────────────────────────────────────

    public function sesionesCerradas(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): Collection
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        return SesionCaja::query()
            ->whereNotNull('fecha_cierre')
            ->whereBetween('fecha_cierre', [$desde, $hasta])
            ->whereIn('establecimiento_id', $ids)
            ->with(['usuarioApertura', 'usuarioCierre', 'establecimiento', 'gastos.usuario'])
            ->orderByDesc('fecha_cierre')
            ->get([
                'id', 'usuario_apertura_id', 'usuario_cierre_id', 'establecimiento_id',
                'fecha_apertura', 'fecha_cierre', 'monto_inicial',
                'efectivo_esperado', 'efectivo_contado', 'diferencia',
                'total_efectivo', 'total_tarjeta', 'total_gastos', 'total_ventas',
            ]);
    }

    public function sesionDetallePagos(int $sesionCajaId): Collection
    {
        $sesion = SesionCaja::findOrFail($sesionCajaId);
        $this->ensureAccessibleEstablishment($sesion->establecimiento_id);

        return Pago::query()
            ->where('sesion_caja_id', $sesionCajaId)
            ->orderBy('created_at')
            ->get(['pedido_id', 'metodo_pago', 'monto_recibido', 'cambio_devuelto', 'created_at']);
    }

    // ── Cocina / Tandas ──────────────────────────────────────

    public function cocinaTiemposPromedio(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): array
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $normalizeTandaId = fn (EventoAuditoria $e) => $e->tipo_evento === 'pedido_enviado_cocina'
            ? ($e->payload['tanda_id'] ?? null)
            : $e->entidad_id;

        $eventsInRange = EventoAuditoria::query()
            ->whereIn('tipo_evento', [
                'pedido_enviado_cocina',
                'tanda_iniciada_preparacion',
                'tanda_marcada_lista',
                'tanda_entregada',
            ])
            ->whereBetween('created_at', [$desde, $hasta])
            ->get();

        $tandaIds = $eventsInRange->map($normalizeTandaId)->filter()->unique()->values();

        $tandaIds = TandaPedido::query()
            ->whereIn('id', $tandaIds)
            ->whereHas('pedido', fn (Builder $q) => $q->whereIn('establecimiento_id', $ids))
            ->pluck('id');

        if ($tandaIds->isEmpty()) {
            return ['pendiente_preparacion' => 0.0, 'preparacion_lista' => 0.0, 'lista_entregada' => 0.0, 'total_completadas' => 0];
        }

        $tandaTransitions = EventoAuditoria::query()
            ->where('entidad_tipo', TandaPedido::class)
            ->whereIn('entidad_id', $tandaIds)
            ->whereIn('tipo_evento', ['tanda_iniciada_preparacion', 'tanda_marcada_lista', 'tanda_entregada'])
            ->get();

        $pedidoEnvioEvents = EventoAuditoria::query()
            ->where('tipo_evento', 'pedido_enviado_cocina')
            ->get()
            ->filter(fn (EventoAuditoria $e) => in_array($e->payload['tanda_id'] ?? null, $tandaIds->toArray(), false));

        $allEvents = $tandaTransitions->merge($pedidoEnvioEvents)->sortBy('created_at')->values();
        $grouped = $allEvents->groupBy($normalizeTandaId);

        $durations = ['pendiente_preparacion' => [], 'preparacion_lista' => [], 'lista_entregada' => []];
        $completadas = 0;

        foreach ($grouped as $events) {
            $byType = $events->sortBy('created_at')->keyBy('tipo_evento');

            if ($byType->count() < 4) {
                continue;
            }

            $completadas++;
            $durations['pendiente_preparacion'][] = $byType['pedido_enviado_cocina']->created_at->diffInSeconds($byType['tanda_iniciada_preparacion']->created_at);
            $durations['preparacion_lista'][] = $byType['tanda_iniciada_preparacion']->created_at->diffInSeconds($byType['tanda_marcada_lista']->created_at);
            $durations['lista_entregada'][] = $byType['tanda_marcada_lista']->created_at->diffInSeconds($byType['tanda_entregada']->created_at);
        }

        $avgMinutes = fn (array $seconds) => empty($seconds) ? 0.0 : round(array_sum($seconds) / count($seconds) / 60, 1);

        return [
            'pendiente_preparacion' => $avgMinutes($durations['pendiente_preparacion']),
            'preparacion_lista' => $avgMinutes($durations['preparacion_lista']),
            'lista_entregada' => $avgMinutes($durations['lista_entregada']),
            'total_completadas' => $completadas,
        ];
    }

    public function cocinaVolumen(Carbon $desde, Carbon $hasta, ?int $establecimientoId = null): array
    {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $porEstado = TandaPedido::query()
            ->whereHas('pedido', fn (Builder $q) => $q->whereIn('establecimiento_id', $ids))
            ->groupBy('estado_cocina')
            ->selectRaw('estado_cocina, COUNT(*) as total')
            ->pluck('total', 'estado_cocina');

        $porSucursalYPeriodo = TandaPedido::query()
            ->join('pedidos', 'pedidos.id', '=', 'tandas_pedido.pedido_id')
            ->join('establecimientos', 'establecimientos.id', '=', 'pedidos.establecimiento_id')
            ->whereIn('pedidos.establecimiento_id', $ids)
            ->whereBetween('tandas_pedido.created_at', [$desde, $hasta])
            ->groupBy('pedidos.establecimiento_id', 'establecimientos.nombre')
            ->selectRaw('establecimientos.nombre as sucursal, COUNT(*) as total')
            ->get();

        return [
            'por_estado' => $porEstado,
            'por_sucursal' => $porSucursalYPeriodo,
            'total_tandas' => $porSucursalYPeriodo->sum('total'),
        ];
    }

    // ── Actividad / Auditoría ────────────────────────────────

    public function actividad(
        Carbon $desde,
        Carbon $hasta,
        ?int $establecimientoId = null,
        ?int $usuarioId = null,
        ?string $tipoEvento = null,
        int $page = 1,
        int $perPage = 50,
    ): LengthAwarePaginator {
        $ids = $this->resolveEstablecimientoIds($establecimientoId);

        $query = EventoAuditoria::query()
            ->whereBetween('created_at', [$desde, $hasta])
            ->with('usuario');

        if ($usuarioId !== null) {
            $query->where('usuario_id', $usuarioId);
        }

        if ($tipoEvento !== null) {
            $query->where('tipo_evento', $tipoEvento);
        }

        $query->where(function (Builder $q) use ($ids) {
            $q->where(function (Builder $q2) use ($ids) {
                $q2->where('entidad_tipo', Pedido::class)
                    ->whereIn('entidad_id', Pedido::query()->whereIn('establecimiento_id', $ids)->pluck('id'));
            })->orWhere(function (Builder $q2) use ($ids) {
                $q2->where('entidad_tipo', TandaPedido::class)
                    ->whereIn('entidad_id', TandaPedido::query()
                        ->whereHas('pedido', fn (Builder $q3) => $q3->whereIn('establecimiento_id', $ids))
                        ->pluck('id'));
            })->orWhere(function (Builder $q2) use ($ids) {
                $q2->where('entidad_tipo', SesionCaja::class)
                    ->whereIn('entidad_id', SesionCaja::query()->whereIn('establecimiento_id', $ids)->pluck('id'));
            });
        });

        return $query->orderByDesc('created_at')->paginate($perPage, ['*'], 'page', $page);
    }
}
