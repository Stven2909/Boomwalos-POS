<?php

namespace App\Services;

use App\Contracts\EstablishmentContextInterface;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\MetodoPago;
use App\Models\Establecimiento;
use App\Models\EventoAuditoria;
use App\Models\GastoCaja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\SesionCaja;
use App\Models\User;
use App\Services\Gaveta\RegistradoraSincronizacionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CierreCajaService
{
    public function __construct(
        private readonly EstablishmentContextInterface $establishmentContext,
        private readonly PedidoService $pedidoService,
        private readonly RegistradoraSincronizacionService $registradoraSync,
    ) {}

    public function calcularEsperado(SesionCaja $sesion): string
    {
        return $this->calcularResumen($sesion)['efectivo_esperado'];
    }

    /**
     * @param  array<int, array{concepto?: string, monto?: string|float|int, observacion?: ?string}>  $gastosAdicionales
     */
    public function calcularResumen(SesionCaja $sesion, array $gastosAdicionales = []): array
    {
        $totalEfectivo = '0.00';
        $totalTarjeta = '0.00';

        $pagos = Pago::query()
            ->where('sesion_caja_id', $sesion->getKey())
            ->get();

        foreach ($pagos as $pago) {
            $neto = bcsub((string) $pago->monto_recibido, (string) $pago->cambio_devuelto, 2);

            if ($pago->metodo_pago === MetodoPago::EFECTIVO) {
                $totalEfectivo = bcadd($totalEfectivo, $neto, 2);
            } else {
                $totalTarjeta = bcadd($totalTarjeta, $neto, 2);
            }
        }

        $totalGastos = '0.00';
        $gastosRegistrados = GastoCaja::query()
            ->where('sesion_caja_id', $sesion->getKey())
            ->pluck('monto');

        foreach ($gastosRegistrados as $monto) {
            $totalGastos = bcadd($totalGastos, bcadd((string) $monto, '0', 2), 2);
        }

        foreach ($gastosAdicionales as $gasto) {
            $monto = trim((string) ($gasto['monto'] ?? '0'));
            if (is_numeric($monto) && (float) $monto > 0) {
                $totalGastos = bcadd($totalGastos, bcadd($monto, '0', 2), 2);
            }
        }

        $brutoEfectivo = bcadd((string) $sesion->monto_inicial, $totalEfectivo, 2);

        return [
            'monto_inicial' => bcadd((string) $sesion->monto_inicial, '0', 2),
            'total_efectivo' => $totalEfectivo,
            'total_tarjeta' => $totalTarjeta,
            'total_ventas' => bcadd($totalEfectivo, $totalTarjeta, 2),
            'total_gastos' => $totalGastos,
            'efectivo_esperado' => bcsub($brutoEfectivo, $totalGastos, 2),
        ];
    }

    /**
     * @param  array<int, array{concepto?: string, monto?: string|float|int, observacion?: ?string}>  $gastos
     */
    public function cerrar(SesionCaja $sesion, string $efectivoContado, User $actor, array $gastos = []): SesionCaja
    {
        if (! $actor->can('cerrar_caja')) {
            throw new AuthorizationException('No tienes permiso para cerrar la caja.');
        }

        if ($this->establishmentContext->id() !== (int) $sesion->establecimiento_id) {
            throw new AuthorizationException('La caja no pertenece a la sucursal activa.');
        }

        $gastosNormalizados = $this->normalizeGastos($gastos);

        $cerrada = DB::transaction(function () use ($sesion, $efectivoContado, $actor, $gastosNormalizados): SesionCaja {
            Establecimiento::query()
                ->lockForUpdate()
                ->findOrFail($sesion->establecimiento_id);

            $sesion = SesionCaja::query()
                ->lockForUpdate()
                ->findOrFail($sesion->getKey());

            if ($sesion->fecha_cierre !== null) {
                throw ValidationException::withMessages([
                    'sesion' => 'Esta caja ya fue cerrada.',
                ]);
            }

            $this->pedidoService->discardEmptyDraftsForEstablishment($actor);
            $this->ensureNoOpenOrders($sesion);

            $contado = $this->normalizeAmount($efectivoContado);

            foreach ($gastosNormalizados as $gasto) {
                GastoCaja::create([
                    'sesion_caja_id' => $sesion->getKey(),
                    'establecimiento_id' => $sesion->establecimiento_id,
                    'usuario_id' => $actor->getKey(),
                    'concepto' => $gasto['concepto'],
                    'monto' => $gasto['monto'],
                    'observacion' => $gasto['observacion'],
                ]);
            }

            $resumen = $this->calcularResumen($sesion);
            $diferencia = bcsub($contado, $resumen['efectivo_esperado'], 2);

            $sesion->update([
                'usuario_cierre_id' => $actor->getKey(),
                'total_efectivo' => $resumen['total_efectivo'],
                'total_tarjeta' => $resumen['total_tarjeta'],
                'total_ventas' => $resumen['total_ventas'],
                'total_gastos' => $resumen['total_gastos'],
                'efectivo_esperado' => $resumen['efectivo_esperado'],
                'efectivo_contado' => $contado,
                'diferencia' => $diferencia,
                'fecha_cierre' => now(),
            ]);

            $this->audit($sesion, $actor, 'caja_cerrada', [
                'monto_inicial' => $resumen['monto_inicial'],
                'total_efectivo' => $resumen['total_efectivo'],
                'total_tarjeta' => $resumen['total_tarjeta'],
                'total_ventas' => $resumen['total_ventas'],
                'total_gastos' => $resumen['total_gastos'],
                'gastos' => $gastosNormalizados,
                'efectivo_esperado' => $resumen['efectivo_esperado'],
                'efectivo_contado' => $contado,
                'diferencia' => $diferencia,
            ]);

            return $sesion->fresh(['usuarioApertura', 'usuarioCierre', 'gastos']);
        });

        $this->registradoraSync->registrarCierre($cerrada, $actor);

        return $cerrada;
    }

    /**
     * Registra un gasto de caja en una sesión activa durante el turno.
     * Al cerrar el día, este gasto ya aparece sumado y descontado del efectivo esperado.
     */
    public function registrarGastoEnTurno(
        SesionCaja $sesion,
        string $concepto,
        string $monto,
        User $actor,
        ?string $observacion = null,
    ): GastoCaja {
        if (! $actor->can('cerrar_caja') && ! $actor->can('abrir_caja') && ! $actor->can('crear_pedido')) {
            throw new AuthorizationException('No tienes permiso para reportar gastos de caja.');
        }

        if ($this->establishmentContext->id() !== (int) $sesion->establecimiento_id) {
            throw new AuthorizationException('La caja no pertenece a la sucursal activa.');
        }

        $normalizados = $this->normalizeGastos([[
            'concepto' => $concepto,
            'monto' => $monto,
            'observacion' => $observacion,
        ]]);

        if ($normalizados === []) {
            throw ValidationException::withMessages([
                'gastos' => 'Indica el concepto y el monto del gasto.',
            ]);
        }

        $item = $normalizados[0];

        return DB::transaction(function () use ($sesion, $item, $actor): GastoCaja {
            $sesion = SesionCaja::query()->lockForUpdate()->findOrFail($sesion->getKey());

            if ($sesion->fecha_cierre !== null) {
                throw ValidationException::withMessages([
                    'sesion' => 'No puedes reportar gastos en una caja ya cerrada.',
                ]);
            }

            $gasto = GastoCaja::create([
                'sesion_caja_id' => $sesion->getKey(),
                'establecimiento_id' => $sesion->establecimiento_id,
                'usuario_id' => $actor->getKey(),
                'concepto' => $item['concepto'],
                'monto' => $item['monto'],
                'observacion' => $item['observacion'],
            ]);

            $this->audit($sesion, $actor, 'gasto_caja_registrado', [
                'gasto_id' => $gasto->getKey(),
                'concepto' => $gasto->concepto,
                'monto' => $gasto->monto,
            ]);

            return $gasto;
        });
    }

    private function ensureNoOpenOrders(SesionCaja $sesion): void
    {
        $openOrders = Pedido::query()
            ->where('establecimiento_id', $sesion->establecimiento_id)
            ->whereIn('estado_comercial', [
                EstadoComercialPedido::ABIERTO->value,
                EstadoComercialPedido::PENDIENTE_COBRO->value,
            ])
            ->whereHas('detalles', fn ($query) => $query->where('estado_linea', EstadoLineaPedido::ACTIVA->value))
            ->count();

        if ($openOrders > 0) {
            $pendientes = $openOrders === 1 ? 'pedido pendiente' : 'pedidos pendientes';

            throw ValidationException::withMessages([
                'pedidos_abiertos' => "No puedes cerrar la caja. Hay {$openOrders} {$pendientes} por resolver. Resuelve esos pedidos antes de cerrar el turno.",
            ]);
        }
    }

    private function normalizeAmount(string $value): string
    {
        $raw = trim($value);

        if ($raw === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $raw)) {
            throw ValidationException::withMessages([
                'efectivoContado' => 'Escribe un monto contado válido con hasta dos decimales.',
            ]);
        }

        $amount = bcadd($raw, '0', 2);

        if (bccomp($amount, '0', 2) < 0) {
            throw ValidationException::withMessages([
                'efectivoContado' => 'El monto contado no puede ser negativo.',
            ]);
        }

        return $amount;
    }

    /**
     * @param  array<int, array{concepto?: string, monto?: string|float|int, observacion?: ?string}>  $gastos
     * @return array<int, array{concepto: string, monto: string, observacion: ?string}>
     */
    private function normalizeGastos(array $gastos): array
    {
        $normalizados = [];

        foreach ($gastos as $idx => $gasto) {
            $concepto = trim((string) ($gasto['concepto'] ?? ''));
            $rawMonto = trim((string) ($gasto['monto'] ?? ''));
            $observacion = trim((string) ($gasto['observacion'] ?? ''));

            if ($concepto === '' && $rawMonto === '') {
                continue;
            }

            if (mb_strlen($concepto) < 2) {
                throw ValidationException::withMessages([
                    'gastos' => 'El gasto #'.($idx + 1).' debe indicar un concepto (mínimo 2 caracteres).',
                ]);
            }

            if ($rawMonto === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawMonto) || (float) $rawMonto <= 0) {
                throw ValidationException::withMessages([
                    'gastos' => "El gasto \"{$concepto}\" debe tener un monto mayor a \$0.00.",
                ]);
            }

            $normalizados[] = [
                'concepto' => mb_substr($concepto, 0, 150),
                'monto' => bcadd($rawMonto, '0', 2),
                'observacion' => $observacion !== '' ? mb_substr($observacion, 0, 250) : null,
            ];
        }

        return $normalizados;
    }

    private function audit(SesionCaja $sesion, User $actor, string $tipoEvento, array $payload = []): void
    {
        EventoAuditoria::create([
            'entidad_tipo' => SesionCaja::class,
            'entidad_id' => $sesion->getKey(),
            'usuario_id' => $actor->getKey(),
            'tipo_evento' => $tipoEvento,
            'payload' => $payload,
        ]);
    }
}
