<?php

namespace App\Application\Fiscal;

use App\Enums\EstadoColaVentaFiscal;
use App\Enums\EstadoVentaFiscal;
use App\Models\ConfiguracionFiscal;
use App\Models\ContribuyenteFrecuente;
use App\Models\EventoAuditoria;
use App\Models\User;
use App\Models\VentaFiscalPos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Red de seguridad administrativa (Plan Final v5.2 Fase 9):
 * Invalida una Factura de Consumidor Final (DTE-01) ya sellada usando
 * `tipoAnulacion = 2` (rescisión) con responsables reales (Regla 13.1.1.1),
 * sondea la confirmación asíncrona en Hacienda, emite el CCF (DTE-03) de forma
 * idempotente y reasigna el tracking del portal QR para que el mismo ticket sirva el 03.
 */
class InvalidacionCcfService
{
    public const DEFAULT_MAX_POLL_ATTEMPTS = 15;

    public const DEFAULT_POLL_SLEEP_MS = 2000;

    public function __construct(
        private readonly FiscalClient $fiscalClient,
    ) {}

    public function validarPlazo(VentaFiscalPos $venta, ?string $tipoDte = null): void
    {
        $tipo = $tipoDte ?? (string) data_get($venta->cola?->payload_envio, 'tipoDte', '01');
        $emision = ($venta->fecha_emision ?? $venta->created_at ?? now())
            ->copy()
            ->setTimezone('America/El_Salvador')
            ->startOfDay();
        $hoy = now('America/El_Salvador')->startOfDay();

        if ($tipo === '01') {
            $limite = $emision->copy()->addMonthsNoOverflow(3);
            if ($hoy->greaterThan($limite)) {
                throw ValidationException::withMessages([
                    'plazo' => "El plazo legal de 3 meses para invalidar esta Factura venció el {$limite->format('d/m/Y')}.",
                ]);
            }

            return;
        }

        if ($tipo === '03') {
            $limite = $this->decimoDiaHabilMesSiguiente($emision);
            if ($hoy->greaterThan($limite)) {
                throw ValidationException::withMessages([
                    'plazo' => "El plazo de 10 días hábiles del mes siguiente para invalidar este CCF venció el {$limite->format('d/m/Y')}. Debe emitirse una Nota de Crédito (DTE-05).",
                ]);
            }
        }
    }

    /**
     * Ejecuta el ciclo completo:
     * 1. Valida plazo legal, datos reales de responsable/solicitante y receptor CCF completo.
     * 2. Invalida el DTE-01 en ApiFact (`tipoAnulacion = 2`) y sondea `/eventos` hasta `SEALED`
     *    (porque `POST /eventos` responde 202 `NO_SEAL` y procesa en cola).
     * 3. Emite el nuevo DTE-03 (CCF) con `fecha_emision` determinista (idempotente ante reintentos)
     *    y persiste los datos del nuevo DTE en `ventas_fiscales_pos`.
     * 4. Reasigna el tracking en `portal_pedidos` (si el pedido no existía en portal → 404 no bloquea).
     */
    public function invalidarYReemitirCcf(
        VentaFiscalPos $venta,
        array $datosInvalidacion,
        array $datosCcf,
        User $actor,
        bool $guardarFrecuente = false,
        int $maxPollAttempts = self::DEFAULT_MAX_POLL_ATTEMPTS,
        int $pollSleepMs = self::DEFAULT_POLL_SLEEP_MS,
    ): VentaFiscalPos {
        $venta->loadMissing(['establecimiento.configuracionFiscal', 'pedido.detalles.producto', 'pedido.detalles.combo', 'cola']);

        if ($venta->estado !== EstadoVentaFiscal::SINCRONIZADO || blank($venta->codigo_generacion) || blank($venta->sello_recepcion)) {
            throw ValidationException::withMessages([
                'venta' => 'Solo se puede invalidar un DTE sellado por Hacienda con código de generación y sello.',
            ]);
        }

        $config = $venta->establecimiento?->configuracionFiscal;
        if (! $config instanceof ConfiguracionFiscal || ! $config->fiscal_habilitada) {
            throw ValidationException::withMessages([
                'venta' => 'El establecimiento no tiene configuración fiscal activa.',
            ]);
        }

        $tipoOriginal = (string) data_get($venta->cola?->payload_envio, 'tipoDte', '01');
        $this->validarPlazo($venta, $tipoOriginal);

        $invalidacionPayload = $this->validarDatosInvalidacion($datosInvalidacion);
        $receptorCcf = $this->validarReceptorCcf($datosCcf);

        $codigoOriginal = (string) $venta->codigo_generacion;
        $fechaEmisionOriginal = ($venta->fecha_emision ?? $venta->created_at)?->toIso8601String();
        $idempotencyInv = 'inv-01-03-'.$venta->getKey().'-'.$codigoOriginal;

        // Paso 1: Invalidar el DTE original (tipoAnulacion = 2) y esperar confirmación SEALED en /eventos.
        $respInvalidacion = $this->fiscalClient->invalidarDte(
            $config,
            $codigoOriginal,
            $invalidacionPayload,
            $idempotencyInv,
        );

        $this->esperarConfirmacionInvalidacion(
            $config,
            $codigoOriginal,
            $respInvalidacion,
            $maxPollAttempts,
            $pollSleepMs,
        );

        // Paso 2: Emitir el nuevo DTE-03 (CCF) con `fecha_emision` determinista para que
        // cualquier reintento posterior (ej. si falló /reasignar) reutilice el mismo hash sin 409.
        $fechaEmisionCcf = $this->resolverFechaEmisionDeterminista($venta);
        $payloadCcf = $this->construirPayloadCcf($venta, $config, $receptorCcf, $codigoOriginal, $fechaEmisionCcf);
        $respCcf = $this->fiscalClient->enviarVenta($config, $payloadCcf);

        $nuevoCodigo = (string) ($respCcf['codigoGeneracion'] ?? $respCcf['codigo_generacion'] ?? '');
        if ($nuevoCodigo === '') {
            throw ValidationException::withMessages([
                'ccf' => 'El DTE-01 fue invalidado, pero ApiFact no devolvió el código de generación del nuevo CCF.',
            ]);
        }

        $nuevoControl = $respCcf['numeroControl'] ?? $respCcf['numero_control'] ?? null;
        $nuevoSello = $respCcf['selloRecepcion'] ?? $respCcf['sello_recepcion'] ?? null;
        $estadoFiscalNuevo = strtoupper((string) ($respCcf['estadoFiscal'] ?? ''));

        if ($guardarFrecuente) {
            ContribuyenteFrecuente::query()->updateOrCreate(
                [
                    'establecimiento_id' => $venta->establecimiento_id,
                    'nit' => $receptorCcf['nit'],
                ],
                [
                    'nrc' => $receptorCcf['nrc'],
                    'nombre' => $receptorCcf['nombre'],
                    'nombre_comercial' => $receptorCcf['nombreComercial'],
                    'cod_actividad' => $receptorCcf['codActividad'],
                    'desc_actividad' => $receptorCcf['descActividad'],
                    'departamento' => $receptorCcf['departamento'],
                    'municipio' => $receptorCcf['municipio'],
                    'distrito' => $receptorCcf['distrito'],
                    'complemento' => $receptorCcf['direccion'],
                    'telefono' => $receptorCcf['telefono'],
                    'correo' => $receptorCcf['correo'],
                ],
            );
        }

        // Paso 3: Reasignar el tracking del portal QR al nuevo DTE-03.
        // Si la orden no existía en portal_pedidos (404), no aborta el CCF ya emitido.
        $portalReasignado = false;
        if (filled($venta->referencia)) {
            try {
                $this->fiscalClient->reasignarTrackingPortal(
                    $config,
                    (string) $venta->referencia,
                    $nuevoCodigo,
                    $invalidacionPayload['motivoAnulacion'],
                );
                $portalReasignado = true;
            } catch (FiscalApiException $exception) {
                if ($exception->status !== 404) {
                    throw $exception;
                }

                Log::warning('No se encontró pedido en portal_pedidos al reasignar tracking 01→03 (404); el CCF fue emitido correctamente.', [
                    'venta_fiscal_pos_id' => $venta->getKey(),
                    'referencia' => $venta->referencia,
                    'codigo_nuevo' => $nuevoCodigo,
                ]);
            }
        }

        // Paso 4: Actualizar la venta fiscal local al DTE-03 vigente y auditar (incluye fecha_emision_original).
        $selladoNuevo = $estadoFiscalNuevo === 'SEALED' || filled($nuevoSello);
        $venta->update([
            'codigo_generacion' => $nuevoCodigo,
            'numero_control' => $nuevoControl,
            'sello_recepcion' => $nuevoSello,
            'fecha_emision' => Carbon::parse($fechaEmisionCcf),
            'ambiente' => (string) ($config->ambiente ?: $venta->ambiente ?: '01'),
            'estado' => $selladoNuevo ? EstadoVentaFiscal::SINCRONIZADO->value : EstadoVentaFiscal::NO->value,
            'sincronizado_at' => $selladoNuevo ? now() : $venta->sincronizado_at,
        ]);

        if ($venta->cola !== null) {
            $payloadCola = (array) ($venta->cola->payload_envio ?? []);
            $payloadCola['tipoDte'] = '03';
            unset($payloadCola['_reemision_ccf_fecha']);
            $venta->cola->update([
                'payload_envio' => $payloadCola,
                'estado' => $selladoNuevo ? EstadoColaVentaFiscal::ENVIADO->value : EstadoColaVentaFiscal::PENDIENTE->value,
            ]);
        }

        EventoAuditoria::create([
            'entidad_tipo' => VentaFiscalPos::class,
            'entidad_id' => $venta->getKey(),
            'usuario_id' => $actor->getKey(),
            'tipo_evento' => 'dte_invalidado_y_reemitido_ccf',
            'payload' => [
                'referencia' => $venta->referencia,
                'codigo_invalidado' => $codigoOriginal,
                'fecha_emision_original' => $fechaEmisionOriginal,
                'codigo_nuevo' => $nuevoCodigo,
                'numero_control_nuevo' => $nuevoControl,
                'portal_reasignado' => $portalReasignado,
                'tipo_anulacion' => 2,
                'motivo' => $invalidacionPayload['motivoAnulacion'],
                'responsable' => $invalidacionPayload['nombreResponsable'],
            ],
        ]);

        return $venta->fresh(['cola']);
    }

    private function esperarConfirmacionInvalidacion(
        ConfiguracionFiscal $config,
        string $codigoOriginal,
        array $respInicial,
        int $maxPollAttempts,
        int $pollSleepMs,
    ): void {
        $estado = strtoupper((string) ($respInicial['estadoFiscal'] ?? ''));

        if ($estado === 'SEALED') {
            return;
        }

        if ($estado === 'REJECTED') {
            throw ValidationException::withMessages([
                'invalidacion' => 'Hacienda rechazó la invalidación del DTE original. No se emitió el CCF.',
            ]);
        }

        $codigoEvento = (string) ($respInicial['codigoGeneracion'] ?? '');

        for ($intento = 0; $intento < $maxPollAttempts; $intento++) {
            if ($pollSleepMs > 0) {
                usleep($pollSleepMs * 1000);
            }

            $eventos = $this->fiscalClient->consultarEventosDte($config, $codigoOriginal);
            $estadoActual = $this->extraerEstadoInvalidacion($eventos, $codigoEvento);

            if ($estadoActual === 'SEALED') {
                return;
            }

            if ($estadoActual === 'REJECTED') {
                throw ValidationException::withMessages([
                    'invalidacion' => 'Hacienda rechazó la invalidación del DTE original. No se emitió el CCF.',
                ]);
            }
        }

        throw ValidationException::withMessages([
            'invalidacion' => 'La invalidación fue enviada a Hacienda y sigue en proceso. Espera unos segundos y vuelve a ejecutar esta acción para completar el CCF (el reintento es seguro e idempotente).',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $eventos
     */
    private function extraerEstadoInvalidacion(array $eventos, string $codigoEvento): string
    {
        foreach ($eventos as $evento) {
            $tipo = strtoupper((string) ($evento['tipo_evento'] ?? $evento['tipoEvento'] ?? ''));
            if ($tipo !== 'INVALIDACION') {
                continue;
            }

            $codigo = (string) ($evento['codigo_generacion'] ?? $evento['codigoGeneracion'] ?? '');
            if ($codigoEvento !== '' && $codigo !== '' && strcasecmp($codigo, $codigoEvento) !== 0) {
                continue;
            }

            return strtoupper((string) ($evento['estado_fiscal'] ?? $evento['estadoFiscal'] ?? ''));
        }

        return '';
    }

    private function resolverFechaEmisionDeterminista(VentaFiscalPos $venta): string
    {
        $guardada = data_get($venta->cola?->payload_envio, '_reemision_ccf_fecha');
        if (is_string($guardada) && trim($guardada) !== '') {
            return $guardada;
        }

        $fecha = now('America/El_Salvador')->toIso8601String();

        if ($venta->cola !== null) {
            $payloadCola = (array) ($venta->cola->payload_envio ?? []);
            $payloadCola['_reemision_ccf_fecha'] = $fecha;
            $venta->cola->update(['payload_envio' => $payloadCola]);
        }

        return $fecha;
    }

    private function validarDatosInvalidacion(array $datos): array
    {
        $motivo = trim((string) ($datos['motivo'] ?? ''));
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages([
                'motivo' => 'Ingresa un motivo de invalidación de al menos 5 caracteres.',
            ]);
        }

        $nombreResp = trim((string) ($datos['nombre_responsable'] ?? ''));
        $tipDocResp = trim((string) ($datos['tip_doc_responsable'] ?? '13'));
        $numDocResp = trim((string) ($datos['num_doc_responsable'] ?? ''));

        if ($nombreResp === '' || $this->esFicticioOVacio($numDocResp)) {
            throw ValidationException::withMessages([
                'responsable' => 'Debes indicar nombre y documento real de quien realiza la invalidación (no se permiten ceros).',
            ]);
        }

        $nombreSol = trim((string) ($datos['nombre_solicita'] ?? ''));
        $tipDocSol = trim((string) ($datos['tip_doc_solicita'] ?? '13'));
        $numDocSol = trim((string) ($datos['num_doc_solicita'] ?? ''));

        if ($nombreSol === '' || strtoupper($nombreSol) === 'CONSUMIDOR FINAL' || $this->esFicticioOVacio($numDocSol)) {
            throw ValidationException::withMessages([
                'solicitante' => 'Debes indicar nombre y documento real de quien solicita la invalidación (Regla 13.1.1.1).',
            ]);
        }

        return [
            'tipoEvento' => 'INVALIDACION',
            'tipoAnulacion' => 2,
            'motivoAnulacion' => $motivo,
            'nombreResponsable' => $nombreResp,
            'tipDocResponsable' => $tipDocResp,
            'numDocResponsable' => $numDocResp,
            'nombreSolicita' => $nombreSol,
            'tipDocSolicita' => $tipDocSol,
            'numDocSolicita' => $numDocSol,
        ];
    }

    private function validarReceptorCcf(array $datos): array
    {
        $nit = preg_replace('/\D/', '', (string) ($datos['nit'] ?? '')) ?: '';
        $nrc = preg_replace('/\D/', '', (string) ($datos['nrc'] ?? '')) ?: '';
        $nombre = trim((string) ($datos['nombre'] ?? ''));
        $nombreComercial = trim((string) ($datos['nombreComercial'] ?? $datos['nombre_comercial'] ?? ''));
        $codActividad = trim((string) ($datos['codActividad'] ?? $datos['cod_actividad'] ?? ''));
        $descActividad = trim((string) ($datos['descActividad'] ?? $datos['desc_actividad'] ?? ''));
        $departamento = trim((string) ($datos['departamento'] ?? ''));
        $municipio = trim((string) ($datos['municipio'] ?? ''));
        $distrito = trim((string) ($datos['distrito'] ?? ''));
        $direccion = trim((string) ($datos['direccion'] ?? $datos['complemento'] ?? ''));
        $telefono = trim((string) ($datos['telefono'] ?? ''));
        $correo = strtolower(trim((string) ($datos['correo'] ?? '')));

        if (! in_array(strlen($nit), [9, 14], true)) {
            throw ValidationException::withMessages(['ccf' => 'El NIT del CCF debe tener 14 dígitos (o 9 homologados).']);
        }
        if (strlen($nrc) < 2 || strlen($nrc) > 8) {
            throw ValidationException::withMessages(['ccf' => 'El NRC del CCF debe tener entre 2 y 8 dígitos.']);
        }
        if ($nombre === '' || $descActividad === '' || $direccion === '') {
            throw ValidationException::withMessages(['ccf' => 'Nombre, descripción de actividad y dirección son obligatorios para CCF.']);
        }
        if (preg_match('/^\d{5,6}$/', $codActividad) !== 1) {
            throw ValidationException::withMessages(['ccf' => 'El código de actividad económica (CAT-019) debe tener 5 o 6 dígitos.']);
        }
        foreach (['departamento' => $departamento, 'municipio' => $municipio, 'distrito' => $distrito] as $label => $code) {
            if (preg_match('/^\d{2}$/', $code) !== 1) {
                throw ValidationException::withMessages(['ccf' => "El código de {$label} del CCF debe ser numérico de 2 dígitos."]);
            }
        }
        if ($correo !== '') {
            $len = mb_strlen($correo);
            if ($len < 6 || $len > 100 || ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['ccf' => 'El correo del receptor CCF debe ser válido (6 a 100 caracteres) o vacío.']);
            }
        }

        return [
            'nit' => $nit,
            'nrc' => $nrc,
            'nombre' => $nombre,
            'nombreComercial' => $nombreComercial !== '' ? $nombreComercial : $nombre,
            'codActividad' => $codActividad,
            'descActividad' => $descActividad,
            'departamento' => $departamento,
            'municipio' => $municipio,
            'distrito' => $distrito,
            'direccion' => $direccion,
            'telefono' => $telefono !== '' ? $telefono : null,
            'correo' => $correo !== '' ? $correo : null,
        ];
    }

    private function construirPayloadCcf(
        VentaFiscalPos $venta,
        ConfiguracionFiscal $config,
        array $receptorCcf,
        string $codigoOriginal,
        string $fechaEmisionCcf,
    ): array {
        $items = (array) data_get($venta->cola?->payload_envio, 'items', []);
        if ($items === [] && $venta->pedido !== null) {
            foreach ($venta->pedido->detalles as $detalle) {
                if ($detalle->estado_linea && $detalle->estado_linea->value === 'CANCELADA') {
                    continue;
                }
                $items[] = [
                    'nombre' => $detalle->combo?->nombre ?? $detalle->producto?->nombre ?? 'Consumo en Restaurante',
                    'cantidad' => (float) ($detalle->cantidad ?? 1),
                    'precio_unitario' => (float) ($detalle->precio_unitario ?? 0),
                ];
            }
        }
        if ($items === []) {
            $items[] = [
                'nombre' => 'Consumo de Alimentos y Bebidas',
                'cantidad' => 1,
                'precio_unitario' => (float) $venta->monto_total,
            ];
        }

        $metodoCodigo = match (strtoupper((string) $venta->metodo_pago)) {
            'TARJETA' => '02',
            'TRANSFERENCIA' => '05',
            default => '01',
        };

        return [
            'establecimiento' => (string) ($config->codigo_establecimiento ?: 'M001'),
            'puntoVenta' => (string) ($config->codigo_punto_venta ?: 'P001'),
            'tipoDte' => '03',
            'propina' => round((float) data_get($venta->cola?->payload_envio, 'propina', $venta->pedido?->propinaMonto() ?? 0.0), 2),
            'condicionOperacion' => 1,
            'metodoPago' => $metodoCodigo,
            'cliente' => $receptorCcf,
            'items' => $items,
            'clave_reintento' => 'reem-ccf-'.$venta->getKey().'-'.$codigoOriginal,
            'fecha_emision' => $fechaEmisionCcf,
        ];
    }

    private function decimoDiaHabilMesSiguiente(Carbon $fechaEmision): Carbon
    {
        $cursor = $fechaEmision->copy()->addMonthNoOverflow()->startOfMonth();
        $habiles = 0;

        while ($habiles < 10) {
            if (! $cursor->isWeekend()) {
                $habiles++;
                if ($habiles === 10) {
                    return $cursor;
                }
            }
            $cursor->addDay();
        }

        return $cursor;
    }

    private function esFicticioOVacio(string $documento): bool
    {
        $limpio = trim($documento);
        if ($limpio === '') {
            return true;
        }
        $digitos = preg_replace('/\D/', '', $limpio) ?? '';

        return $digitos !== '' && preg_match('/^0+$/', $digitos) === 1;
    }
}
