<?php

namespace App\Services;

use App\Application\Printing\QueueTicketResult;
use App\Application\Printing\RenderCustomerTicket;
use App\Contracts\AuditLoggerInterface;
use App\Contracts\EstablishmentContextInterface;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoDocumentoFiscal;
use App\Enums\EstadoImpresion;
use App\Enums\EstadoLineaPedido;
use App\Enums\MetodoPago;
use App\Enums\TipoImpresora;
use App\Enums\TipoPedido;
use App\Enums\TipoTrabajoImpresion;
use App\Jobs\ProcessPrintJob;
use App\Models\DocumentoFiscal;
use App\Models\Impresora;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\SesionCaja;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Services\Portal\PortalSnapshotRegistrar;
use App\Services\Printing\ComandaDispatcher;
use App\Support\CatalogoActividadMh;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CobroService
{
    /** Umbral legal obligatorio de identificación (Art. 119 Código Tributario). */
    public const ART119_UMBRAL_USD = 25000.00;

    public function __construct(
        private readonly EstablishmentContextInterface $establishmentContext,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly FiscalSaleRegistrar $fiscalSaleRegistrar,
        private readonly PortalSnapshotRegistrar $portalSnapshotRegistrar,
        private readonly ComandaDispatcher $comandaDispatcher,
        private readonly RenderCustomerTicket $ticketRenderer,
    ) {}

    public function chargeAndSend(
        Pedido $pedido,
        MetodoPago $metodo,
        ?string $montoRecibido,
        User $actor,
        ?array $tarjeta = null,
        ?array $datosFiscales = null,
    ): array {
        if (! $actor->can('cobrar_pedido')) {
            throw new AuthorizationException('No tienes permiso para cobrar pedidos.');
        }

        $identidad = $this->fiscalSaleRegistrar->preparar($pedido);

        [$pago, $comandaJobs, $ticketJob, $fiscalContext] = DB::transaction(
            function () use ($pedido, $metodo, $montoRecibido, $actor, $tarjeta, $identidad, $datosFiscales): array {
                return $this->applyCharge(
                    $pedido,
                    $metodo,
                    $montoRecibido,
                    $actor,
                    tarjeta: $tarjeta,
                    identidad: $identidad,
                    datosFiscales: $datosFiscales,
                );
            },
        );

        $this->registrarVentaFiscal($pago, $identidad, $fiscalContext['receptor'], $fiscalContext['tipo_dte']);

        $comandaJobs->each(function (TrabajoImpresion $job): void {
            if ($job->estado === EstadoImpresion::PENDIENTE) {
                ProcessPrintJob::dispatch($job->getKey())->afterCommit();
            }
        });

        if ($ticketJob && $ticketJob->estado === EstadoImpresion::PENDIENTE) {
            ProcessPrintJob::dispatch($ticketJob->getKey())->afterCommit();
        }

        $ticketResult = match (true) {
            $ticketJob === null || ($ticketJob->estado === EstadoImpresion::ERROR && str_contains((string) $ticketJob->ultimo_error, 'no hay impresora')) => QueueTicketResult::noPrinter(),
            $ticketJob->estado === EstadoImpresion::ERROR => QueueTicketResult::failed($ticketJob->ultimo_error ?? 'Error desconocido'),
            default => QueueTicketResult::created($ticketJob),
        };

        return [$pago, $comandaJobs, $ticketResult];
    }

    public function charge(
        Pedido $pedido,
        MetodoPago $metodo,
        ?string $montoRecibido,
        User $actor,
        ?array $tarjeta = null,
        ?array $datosFiscales = null,
    ): Pago {
        if (! $actor->can('cobrar_pedido')) {
            throw new AuthorizationException('No tienes permiso para cobrar pedidos.');
        }

        $identidad = $this->fiscalSaleRegistrar->preparar($pedido);

        [$pago, , , $fiscalContext] = DB::transaction(
            function () use ($pedido, $metodo, $montoRecibido, $actor, $tarjeta, $identidad, $datosFiscales): array {
                return $this->applyCharge(
                    $pedido,
                    $metodo,
                    $montoRecibido,
                    $actor,
                    tarjeta: $tarjeta,
                    identidad: $identidad,
                    datosFiscales: $datosFiscales,
                );
            },
        );

        $this->registrarVentaFiscal($pago, $identidad, $fiscalContext['receptor'], $fiscalContext['tipo_dte']);

        return $pago;
    }

    private function applyCharge(
        Pedido $pedido,
        MetodoPago $metodo,
        ?string $montoRecibido,
        User $actor,
        ?array $tarjeta = null,
        array $identidad = [],
        ?array $datosFiscales = null,
    ): array {
        $establecimientoId = $this->establishmentId();

        $sesionCaja = $this->activeCashSession($establecimientoId);

        $pedido = Pedido::query()
            ->where('establecimiento_id', $establecimientoId)
            ->lockForUpdate()
            ->findOrFail($pedido->getKey());

        if (! $pedido->estado_comercial->isPayable()) {
            throw ValidationException::withMessages([
                'pago' => 'Este pedido ya fue cobrado o cerrado.',
            ]);
        }

        $detalles = $pedido->detalles()
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->lockForUpdate()
            ->get();

        if ($detalles->isEmpty()) {
            throw ValidationException::withMessages([
                'pago' => 'No puedes cobrar un pedido sin productos activos.',
            ]);
        }

        $pendingLines = $detalles->whereNull('tanda_id')->values();

        if ($pedido->tipo_pedido === TipoPedido::MESA) {
            if ($pedido->estado_comercial !== EstadoComercialPedido::PENDIENTE_COBRO) {
                throw ValidationException::withMessages([
                    'pago' => 'Solicita la cuenta de la mesa antes de cobrarla.',
                ]);
            }

            if ($pendingLines->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'pago' => 'Hay productos de la mesa pendientes de enviar a cocina.',
                ]);
            }
        }

        if ($metodo === MetodoPago::TARJETA) {
            $this->validateCard($tarjeta);
        }

        $subtotal = round((float) $detalles->sum(
            fn ($detalle): float => (float) $detalle->precio_unitario * (int) $detalle->cantidad,
        ), 2);
        $pedido->setRelation('detalles', $detalles);
        $descuentoMonto = $pedido->descuentoMonto();
        $consumoNeto = round(max(0.0, $subtotal - $descuentoMonto), 2);
        $propinaMonto = $pedido->propinaMonto();
        $total = round($consumoNeto + $propinaMonto, 2);

        $updatesTotales = [];
        if ((float) $pedido->descuento_monto !== $descuentoMonto) {
            $updatesTotales['descuento_monto'] = $descuentoMonto;
        }
        if ((float) ($pedido->propina_monto ?? 0) !== $propinaMonto) {
            $updatesTotales['propina_monto'] = $propinaMonto;
        }
        if ($updatesTotales !== []) {
            $pedido->update($updatesTotales);
        }

        $fiscalContext = $this->resolveAndValidateFiscalData($pedido, $total, $datosFiscales);

        if ($fiscalContext['correo_actualizado']) {
            $pedido->update(['correo_cliente' => $fiscalContext['correo_cliente']]);
        }

        [$recibido, $cambio] = $this->resolveAmounts($metodo, $montoRecibido, $total);

        $pago = Pago::create([
            'pedido_id' => $pedido->getKey(),
            'sesion_caja_id' => $sesionCaja->getKey(),
            'metodo_pago' => $metodo,
            'monto_recibido' => $recibido,
            'cambio_devuelto' => $cambio,
            'referencia_externa' => $metodo === MetodoPago::TARJETA ? $this->generateInternalPaymentReference($pedido) : null,
        ]);

        $pedido->update(['estado_comercial' => EstadoComercialPedido::COBRADO]);

        $this->audit($pedido, $actor, 'pedido_cobrado', [
            'pago_id' => $pago->getKey(),
            'metodo_pago' => $metodo->value,
            'propina_activa' => $pedido->propinaActiva(),
            'propina_porcentaje' => $pedido->propinaPorcentaje(),
            'propina_monto' => $propinaMonto,
            'subtotal' => $subtotal,
            'descuento_monto' => $descuentoMonto,
            'descuento_motivo' => $pedido->descuento_motivo,
            'total' => $total,
            'monto_recibido' => $recibido,
            'cambio_devuelto' => $cambio,
            'origen_pedido' => $pedido->origen_pedido?->value,
            'codigo_corto' => $pedido->codigo_corto,
        ]);

        $comandaJobs = $this->comandaDispatcher->dispatch($pedido, $pendingLines);
        $ticketJob = $this->createTicketJob($pedido, $pago, $actor, $identidad);

        if ($comandaJobs->isNotEmpty()) {
            $this->audit($pedido, $actor, 'comanda_en_cola', [
                'trabajos_impresion' => $comandaJobs->map(fn (TrabajoImpresion $job): array => [
                    'id' => $job->getKey(),
                    'area' => $job->area?->value,
                    'estado' => $job->estado->value,
                ])->values()->all(),
            ]);
        }
        $this->audit($pedido, $actor, 'ticket_en_cola', [
            'trabajo_impresion_id' => $ticketJob?->getKey(),
        ]);

        // El snapshot se persiste en el outbox dentro de la transacción del
        // cobro y se transmite después del commit para ambos métodos de pago.
        $this->portalSnapshotRegistrar->encolar($pedido, $pago);

        $pedido->update(['estado_comercial' => EstadoComercialPedido::CERRADO]);

        $mesaLiberada = false;
        if ($pedido->mesa_id) {
            $mesaLiberada = (bool) $pedido->mesa()->first()?->liberarSiSinPedidosActivos($pedido->getKey());
        }

        $this->audit($pedido, $actor, 'pedido_cerrado', [
            'motivo' => $mesaLiberada
                ? 'Cobro completado. Mesa liberada.'
                : 'Cobro completado. La mesa conserva otras cuentas activas.',
        ]);

        return [$pago->fresh(['pedido']), $comandaJobs, $ticketJob, $fiscalContext];
    }

    private function createTicketJob(Pedido $pedido, Pago $pago, User $actor, array $identidad = []): ?TrabajoImpresion
    {
        $printer = Impresora::buscar(TipoImpresora::TICKET, $pedido->establecimiento_id);
        $contenido = $this->ticketRenderer->render($pedido, $pago, $actor, $identidad);
        $uid = hash('sha256', $pedido->getKey().'|TICKET');

        return TrabajoImpresion::firstOrCreate(
            ['original_uid' => $uid],
            [
                'impresora_id' => $printer?->getKey(),
                'pedido_id' => $pedido->getKey(),
                'tipo_trabajo' => TipoTrabajoImpresion::TICKET,
                'estado' => $printer ? EstadoImpresion::PENDIENTE : EstadoImpresion::ERROR,
                'contenido' => $contenido,
                'ultimo_error' => $printer ? null : 'No hay impresora de ticket configurada.',
            ],
        );
    }

    private function registrarVentaFiscal(
        Pago $pago,
        array $identidad = [],
        ?array $receptorFiscal = null,
        string $tipoDte = '01',
    ): void {
        $this->fiscalSaleRegistrar->register($pago, $identidad, $receptorFiscal, $tipoDte);
    }

    /**
     * Valida los datos fiscales previos al cobro (correo 6–100 si se ingresó,
     * CCF completo con distrito explícito, Art. 119 CT > $25,000 y umbral configurable).
     *
     * @return array{tipo_dte: string, receptor: ?array, correo_cliente: ?string, correo_actualizado: bool}
     */
    private function resolveAndValidateFiscalData(Pedido $pedido, float $total, ?array $datosFiscales): array
    {
        $tipoDte = (string) ($datosFiscales['tipo_dte'] ?? '01');

        if (! in_array($tipoDte, ['01', '03'], true)) {
            throw ValidationException::withMessages([
                'tipo_dte' => 'Tipo de documento fiscal no válido. Usa Factura (01) o Crédito Fiscal (03).',
            ]);
        }

        $correoActualizado = is_array($datosFiscales) && array_key_exists('correo_cliente', $datosFiscales);
        $correoRaw = $correoActualizado ? $datosFiscales['correo_cliente'] : $pedido->correo_cliente;
        $correo = $this->validateOptionalEmail($correoRaw);

        $receptor = isset($datosFiscales['receptor']) && is_array($datosFiscales['receptor'])
            ? $datosFiscales['receptor']
            : null;

        if ($receptor !== null) {
            if (array_key_exists('correo', $receptor)) {
                $receptor['correo'] = $this->validateOptionalEmail($receptor['correo']);
            }

            if (empty($receptor['correo']) && empty($receptor['email']) && $correo !== null) {
                $receptor['correo'] = $correo;
            }
        }

        if ($tipoDte === '03') {
            $this->validateCcfReceptor($receptor);
        } else {
            $this->validateIdentificationThresholds($pedido, $total, $receptor);
        }

        return [
            'tipo_dte' => $tipoDte,
            'receptor' => $receptor,
            'correo_cliente' => $correo,
            'correo_actualizado' => $correoActualizado,
        ];
    }

    private function validateOptionalEmail(mixed $raw): ?string
    {
        $clean = strtolower(trim((string) ($raw ?? '')));

        if ($clean === '') {
            return null;
        }

        $length = mb_strlen($clean);
        if ($length < 6 || $length > 100 || ! filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'correo_cliente' => 'El correo electrónico no es válido (debe tener entre 6 y 100 caracteres). Corrígelo o usa "Sin correo".',
            ]);
        }

        return $clean;
    }

    private function validateCcfReceptor(?array $receptor): void
    {
        $required = [
            'nit' => 'NIT',
            'nrc' => 'NRC',
            'nombre' => 'nombre o razón social',
            'codActividad' => 'código de actividad económica',
            'descActividad' => 'descripción de actividad económica',
            'departamento' => 'departamento',
            'municipio' => 'municipio',
            'distrito' => 'distrito',
        ];

        $missing = [];
        foreach ($required as $key => $label) {
            if (trim((string) ($receptor[$key] ?? '')) === '') {
                $missing[] = $label;
            }
        }

        $direccion = trim((string) ($receptor['direccion'] ?? $receptor['complemento'] ?? ''));
        if ($direccion === '') {
            $missing[] = 'dirección';
        }

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'ccf' => 'Para emitir Crédito Fiscal (CCF) faltan datos obligatorios: '.implode(', ', $missing).'.',
            ]);
        }

        $codActividad = trim((string) ($receptor['codActividad'] ?? ''));
        $descActividad = trim((string) ($receptor['descActividad'] ?? ''));
        $errorActividad = CatalogoActividadMh::validar($codActividad, $descActividad);

        if ($errorActividad !== null) {
            throw ValidationException::withMessages([
                'ccf' => $errorActividad,
            ]);
        }

        foreach (['departamento' => 'departamento', 'municipio' => 'municipio', 'distrito' => 'distrito'] as $field => $label) {
            $val = trim((string) ($receptor[$field] ?? ''));
            if (preg_match('/^\d{2}$/', $val) !== 1) {
                throw ValidationException::withMessages([
                    'ccf' => "El código de {$label} del CCF debe ser numérico de 2 dígitos según catálogo MH.",
                ]);
            }
        }
    }

    private function validateIdentificationThresholds(Pedido $pedido, float $total, ?array $receptor): void
    {
        $umbralConfigurable = (float) config('fiscal.umbral_identificacion', 0);
        $excedeArt119 = $total > self::ART119_UMBRAL_USD;
        $excedeUmbral = $umbralConfigurable > 0 && $total >= $umbralConfigurable;

        if (! $excedeArt119 && ! $excedeUmbral) {
            return;
        }

        $fuente = $receptor;
        if ($fuente === null) {
            $pendiente = DocumentoFiscal::query()
                ->where('pedido_id', $pedido->getKey())
                ->where('estado', EstadoDocumentoFiscal::PENDIENTE->value)
                ->value('datos_solicitante');
            $fuente = is_array($pendiente) ? $pendiente : [];
        }

        $nombre = trim((string) ($fuente['nombre'] ?? $pedido->nombre_cliente ?? ''));
        $doc = preg_replace('/\D/', '', (string) ($fuente['nit'] ?? $fuente['dui'] ?? $fuente['numDocumento'] ?? $fuente['documento'] ?? ''));

        if ($nombre !== '' && $doc !== '') {
            return;
        }

        if ($excedeArt119) {
            throw ValidationException::withMessages([
                'identificacion' => 'Por Art. 119 del Código Tributario, toda venta mayor a $25,000.00 requiere nombre y DUI o NIT del cliente.',
            ]);
        }

        throw ValidationException::withMessages([
            'identificacion' => sprintf(
                'Las ventas desde $%s requieren nombre y DUI o NIT del cliente según la configuración fiscal.',
                number_format($umbralConfigurable, 2),
            ),
        ]);
    }

    private function validateCard(?array $tarjeta): void
    {
        if (($tarjeta['aprobada'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'tarjeta' => 'La aprobación del datáfono es obligatoria para cobrar con tarjeta.',
            ]);
        }
    }

    private function resolveAmounts(MetodoPago $metodo, ?string $montoRecibido, float $total): array
    {
        if ($metodo === MetodoPago::TARJETA) {
            return [$total, 0.00];
        }

        $rawAmount = trim((string) $montoRecibido);

        if ($rawAmount === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawAmount)) {
            throw ValidationException::withMessages([
                'montoRecibido' => 'Ingresa un monto en efectivo válido con hasta dos decimales.',
            ]);
        }

        $recibido = round((float) $rawAmount, 2);

        if ($recibido < $total) {
            throw ValidationException::withMessages([
                'montoRecibido' => 'El monto recibido no puede ser menor que el total.',
            ]);
        }

        return [$recibido, round($recibido - $total, 2)];
    }

    private function establishmentId(): int
    {
        return $this->establishmentContext->id();
    }

    private function activeCashSession(int $establecimientoId): SesionCaja
    {
        $sesion = SesionCaja::query()
            ->where('establecimiento_id', $establecimientoId)
            ->whereNull('fecha_cierre')
            ->latest('id')
            ->lockForUpdate()
            ->first();

        if (! $sesion) {
            throw ValidationException::withMessages([
                'sesion' => 'No hay una caja activa. Abre un turno antes de cobrar.',
            ]);
        }

        return $sesion;
    }

    private function audit(Pedido $pedido, User $actor, string $type, array $payload): void
    {
        $this->auditLogger->record($pedido, $actor, $type, $payload);
    }

    private function generateInternalPaymentReference(Pedido $pedido): string
    {
        $fecha = now()->format('ymd');
        $codigo = $pedido->codigo_corto ?? rand(1000, 9999);

        return "REF-{$fecha}-{$codigo}";
    }
}
