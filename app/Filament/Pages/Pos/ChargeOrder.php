<?php

namespace App\Filament\Pages\Pos;

use App\Application\Printing\QueuePreCuentaTicket;
use App\Application\Printing\QueueTicketResult;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\MetodoPago;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use App\Models\ContribuyenteFrecuente;
use App\Models\Pedido;
use App\Services\AdminAuthorizationService;
use App\Services\CobroService;
use App\Services\ConfiguracionService;
use App\Services\Orders\OrderLinePresenter;
use App\Services\PedidoService;
use App\Support\CatalogoActividadMh;
use App\Support\CatalogoGeoMh;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class ChargeOrder extends PosPage
{
    protected static ?string $slug = 'pos/cobro/{pedido}';

    protected static ?string $title = 'Cobrar cuenta';

    protected string $view = 'filament.admin.pages.pos.charge-order';

    public Pedido $pedido;

    public string $metodoPago = MetodoPago::EFECTIVO->value;

    public string $montoRecibido = '';

    public bool $tarjetaAprobada = false;

    public string $tipoDte = '01';

    public string $correoCliente = '';

    public string $busquedaContribuyente = '';

    public string $busquedaActividad = '';

    public bool $mostrarBuscadorActividad = false;

    public bool $mostrarResultadosActividad = true;

    public int $indiceActividadActivo = -1;

    public ?int $selectedContribuyenteId = null;

    /** @var array<string, ?string> */
    public array $ccf = [];

    public bool $ccfModalOpen = false;

    public bool $guardarContribuyenteFrecuente = true;

    public ?string $ccfModalError = null;

    public ?string $ccfModalAviso = null;

    public string $identificacionNombre = '';

    public string $identificacionDocumento = '';

    public bool $descuentoModalOpen = false;

    public string $descuentoTipo = 'PORCENTAJE';

    public string $descuentoValor = '';

    public string $descuentoMotivo = '';

    public string $descuentoAdminUser = '';

    public string $descuentoAdminPin = '';

    public ?string $descuentoModalError = null;

    public ?string $preCuentaFeedback = null;

    public ?string $feedback = null;

    public bool $splitModalOpen = false;

    /** @var array<int, int> */
    public array $splitQuantities = [];

    public string $splitClienteNombre = '';

    public ?string $splitModalError = null;

    public ?int $lastSplitPedidoId = null;

    public ?int $lastSplitPedidoCodigo = null;

    public static function canAccess(): bool
    {
        return auth()->check()
            && auth()->user()->can('crear_pedido')
            && auth()->user()->can('cobrar_pedido');
    }

    public function mount(Pedido $pedido): void
    {
        $establishmentId = $this->establishmentOrNull()?->getKey();

        if ($establishmentId !== null && (int) $pedido->establecimiento_id !== (int) $establishmentId) {
            abort(404);
        }

        if (! $this->ensureCashSession()) {
            return;
        }

        if (! $pedido->estado_comercial->isPayable()) {
            $this->pedido = $pedido;
            session()->flash('pos_feedback', match ($pedido->estado_comercial) {
                EstadoComercialPedido::COBRADO => 'La orden ya fue cobrada.',
                EstadoComercialPedido::CERRADO => 'La orden ya fue cerrada y no se puede cobrar.',
                EstadoComercialPedido::CANCELADO => 'La orden fue cancelada y no se puede cobrar.',
                default => 'La orden ya no está disponible para cobro.',
            });
            $this->redirect(ListaPedidos::getUrl());

            return;
        }

        abort_if(
            $pedido->tipo_pedido === TipoPedido::MESA
                && $pedido->estado_comercial !== EstadoComercialPedido::PENDIENTE_COBRO,
            409,
            'La mesa todavía no ha solicitado la cuenta.',
        );

        $this->pedido = $pedido;
        $this->correoCliente = (string) ($pedido->correo_cliente ?? '');
        $this->identificacionNombre = (string) ($pedido->nombre_cliente ?? '');
        $this->ccf = $this->emptyCcf();
        $this->refreshPedido();
    }

    public function backUrl(): string
    {
        return $this->pedido->origen_pedido === OrigenPedido::DISPOSITIVO
            ? ListaPedidos::getUrl()
            : OrderEntry::getUrl(['pedido' => $this->pedido->getKey()]);
    }

    public function updatedMetodoPago(string $metodo): void
    {
        if ($metodo === MetodoPago::TARJETA->value) {
            $this->montoRecibido = number_format($this->total, 2, '.', '');
        }
    }

    public function seleccionarTipoDte(string $tipo): void
    {
        if (! in_array($tipo, ['01', '03'], true)) {
            return;
        }

        $this->tipoDte = $tipo;
        $this->feedback = null;
    }

    public function limpiarCorreo(): void
    {
        $this->correoCliente = '';
        if (array_key_exists('correo', $this->ccf)) {
            $this->ccf['correo'] = null;
        }
        $this->feedback = null;
    }

    public function seleccionarContribuyente(int $id): void
    {
        $contribuyente = ContribuyenteFrecuente::query()
            ->where('establecimiento_id', $this->establishment()->getKey())
            ->find($id);

        if (! $contribuyente) {
            return;
        }

        $this->selectedContribuyenteId = $contribuyente->getKey();
        $this->ccf = $contribuyente->toReceptorArray();
        $this->ccfModalError = null;
        $this->ccfModalAviso = $this->depurarCcfSeleccionado();
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->mostrarResultadosActividad = true;
        $this->indiceActividadActivo = -1;
        if (filled($contribuyente->correo)) {
            $this->correoCliente = (string) $contribuyente->correo;
        }
        $this->busquedaContribuyente = '';
        $this->feedback = null;
    }

    public function limpiarContribuyente(): void
    {
        $this->selectedContribuyenteId = null;
        $this->ccf = $this->emptyCcf();
        $this->ccfModalError = null;
        $this->ccfModalAviso = null;
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->mostrarResultadosActividad = true;
        $this->indiceActividadActivo = -1;
        $this->feedback = null;
    }

    public function abrirModalCcf(): void
    {
        $this->ccfModalError = null;
        if ($this->ccf === []) {
            $this->ccf = $this->emptyCcf();
        }
        if (trim((string) ($this->ccf['correo'] ?? '')) === '' && trim($this->correoCliente) !== '') {
            $this->ccf['correo'] = trim($this->correoCliente);
        }
        $this->ccfModalAviso = $this->depurarCcfSeleccionado();
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = ! CatalogoActividadMh::existe(trim((string) ($this->ccf['codActividad'] ?? '')));
        $this->mostrarResultadosActividad = true;
        $this->indiceActividadActivo = -1;
        $this->ccfModalOpen = true;
    }

    public function cerrarModalCcf(): void
    {
        $this->ccfModalOpen = false;
        $this->ccfModalError = null;
        $this->ccfModalAviso = null;
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->mostrarResultadosActividad = true;
        $this->indiceActividadActivo = -1;
    }

    public function abrirBuscadorActividad(): void
    {
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = true;
        $this->mostrarResultadosActividad = true;
        $this->indiceActividadActivo = -1;
        $this->ccfModalError = null;
    }

    public function cerrarBuscadorActividad(): void
    {
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->mostrarResultadosActividad = false;
        $this->indiceActividadActivo = -1;
    }

    public function cerrarPopupActividad(): void
    {
        $this->mostrarResultadosActividad = false;
        $this->indiceActividadActivo = -1;
    }

    public function moverIndiceActividad(int $paso): void
    {
        $cantidad = count($this->actividadesCcf);

        if ($cantidad === 0 || $paso === 0) {
            $this->indiceActividadActivo = -1;

            return;
        }

        $this->mostrarResultadosActividad = true;

        if ($this->indiceActividadActivo < 0) {
            $this->indiceActividadActivo = $paso > 0 ? 0 : $cantidad - 1;

            return;
        }

        $this->indiceActividadActivo = ($this->indiceActividadActivo + $paso + $cantidad) % $cantidad;
    }

    public function seleccionarActividadActiva(): void
    {
        $actividad = $this->actividadesCcf[$this->indiceActividadActivo] ?? null;

        if (! is_array($actividad) || ! isset($actividad['codigo'])) {
            return;
        }

        $this->seleccionarActividad((string) $actividad['codigo']);
    }

    public function seleccionarActividad(string $codigo): void
    {
        $codigo = trim($codigo);
        $nombre = CatalogoActividadMh::descripcion($codigo);

        if ($nombre === null) {
            $this->ccfModalError = 'La actividad seleccionada no existe en el catálogo MH CAT-019. Selecciona una actividad válida.';

            return;
        }

        $this->ccf['codActividad'] = $codigo;
        $this->ccf['descActividad'] = $nombre;
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->mostrarResultadosActividad = false;
        $this->indiceActividadActivo = -1;
        $this->ccfModalError = null;
        $this->ccfModalAviso = $this->depurarCcfSeleccionado();
    }

    public function aplicarDescripcionOficialActividad(): void
    {
        $codigo = trim((string) ($this->ccf['codActividad'] ?? ''));
        $descripcionOficial = CatalogoActividadMh::descripcion($codigo);

        if ($descripcionOficial === null) {
            $this->ccfModalError = 'El código de actividad seleccionado no existe en el catálogo MH CAT-019. Selecciona una actividad válida.';

            return;
        }

        $this->ccf['descActividad'] = $descripcionOficial;
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->mostrarResultadosActividad = false;
        $this->indiceActividadActivo = -1;
        $this->ccfModalError = null;
        $this->ccfModalAviso = $this->depurarCcfSeleccionado();
    }

    public function updated(string $name, mixed $value = null): void
    {
        if ($name === 'busquedaActividad') {
            $this->mostrarResultadosActividad = true;
            $this->indiceActividadActivo = -1;

            return;
        }

        if ($name === 'ccf.departamento') {
            $this->ccf['municipio'] = '';
            $this->ccf['distrito'] = '';
            $this->ccfModalError = null;
            $this->ccfModalAviso = $this->avisoActividadCcfActual();

            return;
        }

        if ($name === 'ccf.municipio') {
            $this->ccf['distrito'] = '';
            $this->ccfModalError = null;
            $this->ccfModalAviso = $this->avisoActividadCcfActual();
        }
    }

    public function getCanApplyDiscountDirectlyProperty(): bool
    {
        return auth()->user()?->can('aplicar_descuento') ?? false;
    }

    public function printPreCuenta(): void
    {
        try {
            $result = app(QueuePreCuentaTicket::class)->handle($this->pedido, auth()->user());

            if ($result->status === QueueTicketResult::NO_PRINTER) {
                $this->feedback = 'No hay una impresora de tickets activa configurada para imprimir la pre-cuenta.';
                $this->preCuentaFeedback = null;

                return;
            }

            $this->feedback = null;
            $this->preCuentaFeedback = 'Pre-cuenta enviada a impresión (trabajo #'.$result->trabajo?->getKey().').';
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
            if ($this->metodoPago === MetodoPago::TARJETA->value) {
                $this->montoRecibido = number_format($this->total, 2, '.', '');
            }
            $this->feedback = null;
            $pct = rtrim(rtrim(number_format((float) config('pos.propina_porcentaje_default', 10.0), 2, '.', ''), '0'), '.');
            $this->preCuentaFeedback = $activar
                ? "Propina ({$pct}%) agregada al cobro."
                : 'Propina retirada del cobro.';
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo actualizar la propina.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function abrirModalDescuento(): void
    {
        $this->descuentoTipo = (string) ($this->pedido->descuento_tipo ?: 'PORCENTAJE');
        $this->descuentoValor = (float) ($this->pedido->descuento_valor ?? 0) > 0
            ? rtrim(rtrim(number_format((float) $this->pedido->descuento_valor, 2, '.', ''), '0'), '.')
            : '';
        $this->descuentoMotivo = (string) ($this->pedido->descuento_motivo ?? '');
        $this->descuentoAdminUser = '';
        $this->descuentoAdminPin = '';
        $this->descuentoModalError = null;
        $this->descuentoModalOpen = true;
    }

    public function cerrarModalDescuento(): void
    {
        $this->descuentoModalOpen = false;
        $this->descuentoAdminUser = '';
        $this->descuentoAdminPin = '';
        $this->descuentoModalError = null;
    }

    public function elegirPorcentajeRapido(string $porcentaje): void
    {
        $this->descuentoTipo = 'PORCENTAJE';
        $this->descuentoValor = $porcentaje;
        $this->descuentoModalError = null;
    }

    public function elegirMotivoDescuento(string $motivo): void
    {
        $this->descuentoMotivo = $motivo;
        $this->descuentoModalError = null;
    }

    public function aplicarDescuento(): void
    {
        if (! is_numeric($this->descuentoValor)) {
            $this->descuentoModalError = 'Ingresa un valor numérico válido para el descuento.';

            return;
        }

        try {
            $autorizador = app(AdminAuthorizationService::class)->resolveAuthorizer(
                auth()->user(),
                'aplicar_descuento',
                $this->descuentoAdminUser,
                $this->descuentoAdminPin,
                $this->pedido->establecimiento_id,
            );

            $this->pedido = app(PedidoService::class)->applyDiscount(
                $this->pedido,
                $this->descuentoTipo,
                (float) $this->descuentoValor,
                $this->descuentoMotivo,
                auth()->user(),
                $autorizador,
            );
            $this->refreshPedido();
            if ($this->metodoPago === MetodoPago::TARJETA->value) {
                $this->montoRecibido = number_format($this->total, 2, '.', '');
            }
            $this->cerrarModalDescuento();
            $this->feedback = null;
        } catch (ValidationException $exception) {
            $this->descuentoModalError = collect($exception->errors())->flatten()->first() ?? 'No se pudo aplicar el descuento.';
        } catch (\Throwable $exception) {
            $this->descuentoModalError = $exception->getMessage();
        }
    }

    public function quitarDescuento(): void
    {
        if (! $this->canApplyDiscountDirectly && ! $this->descuentoModalOpen) {
            $this->abrirModalDescuento();
            $this->descuentoModalError = 'Para quitar el descuento ingresa el usuario y PIN de un administrador y pulsa "Quitar descuento".';

            return;
        }

        try {
            $autorizador = app(AdminAuthorizationService::class)->resolveAuthorizer(
                auth()->user(),
                'aplicar_descuento',
                $this->descuentoAdminUser,
                $this->descuentoAdminPin,
                $this->pedido->establecimiento_id,
            );

            $this->pedido = app(PedidoService::class)->clearDiscount($this->pedido, auth()->user(), $autorizador);
            $this->refreshPedido();
            if ($this->metodoPago === MetodoPago::TARJETA->value) {
                $this->montoRecibido = number_format($this->total, 2, '.', '');
            }
            $this->cerrarModalDescuento();
            $this->feedback = null;
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->first() ?? 'No se pudo quitar el descuento.';
            if ($this->descuentoModalOpen) {
                $this->descuentoModalError = $message;
            } else {
                $this->feedback = $message;
            }
        } catch (\Throwable $exception) {
            if ($this->descuentoModalOpen) {
                $this->descuentoModalError = $exception->getMessage();
            } else {
                $this->feedback = $exception->getMessage();
            }
        }
    }

    public function guardarDatosCcf(): void
    {
        $nit = preg_replace('/\D/', '', (string) ($this->ccf['nit'] ?? '')) ?: '';
        $nrc = preg_replace('/\D/', '', (string) ($this->ccf['nrc'] ?? '')) ?: '';
        $nombre = trim((string) ($this->ccf['nombre'] ?? ''));
        $nombreComercial = trim((string) ($this->ccf['nombreComercial'] ?? ''));
        $codActividad = trim((string) ($this->ccf['codActividad'] ?? ''));
        $descActividad = trim((string) ($this->ccf['descActividad'] ?? ''));
        $departamento = trim((string) ($this->ccf['departamento'] ?? ''));
        $municipio = trim((string) ($this->ccf['municipio'] ?? ''));
        $distrito = trim((string) ($this->ccf['distrito'] ?? ''));
        $direccion = trim((string) ($this->ccf['direccion'] ?? ''));
        $telefono = trim((string) ($this->ccf['telefono'] ?? ''));
        $correo = strtolower(trim((string) ($this->ccf['correo'] ?? '')));

        $required = [
            'NIT' => $nit,
            'NRC' => $nrc,
            'nombre o razón social' => $nombre,
            'código de actividad' => $codActividad,
            'descripción de actividad' => $descActividad,
            'departamento' => $departamento,
            'municipio' => $municipio,
            'distrito' => $distrito,
            'dirección' => $direccion,
        ];

        $missing = array_keys(array_filter($required, fn (string $value): bool => $value === ''));
        if ($missing !== []) {
            $this->ccfModalError = 'Faltan datos obligatorios para CCF: '.implode(', ', $missing).'.';

            return;
        }

        $errorActividad = CatalogoActividadMh::validar($codActividad, $descActividad);
        if ($errorActividad !== null) {
            $this->ccfModalError = $errorActividad;

            return;
        }

        if (in_array('00', [$departamento, $municipio, $distrito], true)) {
            $this->ccfModalError = 'El CCF del POS atiende únicamente receptores nacionales; el código 00 (extranjeros) no está disponible.';

            return;
        }

        $depurado = CatalogoGeoMh::depurar($departamento, $municipio, $distrito);

        if ($depurado['primer_nivel_invalido'] !== null) {
            $this->ccfModalError = match ($depurado['primer_nivel_invalido']) {
                'departamento' => 'El departamento seleccionado no existe en el catálogo MH vigente (CAT-012).',
                'municipio' => 'El municipio seleccionado no pertenece al departamento indicado según el catálogo MH vigente (CAT-013).',
                'distrito' => 'El distrito seleccionado no pertenece al municipio indicado según el catálogo MH vigente (CAT-008).',
                default => 'La combinación geográfica no es válida según el catálogo MH vigente.',
            };

            return;
        }

        if ($correo !== '') {
            $len = mb_strlen($correo);
            if ($len < 6 || $len > 100 || ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                $this->ccfModalError = 'El correo del contribuyente no es válido (6 a 100 caracteres) o déjalo vacío.';

                return;
            }
        }

        $this->ccf = [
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

        if ($this->guardarContribuyenteFrecuente) {
            $atributos = [
                'nrc' => $nrc,
                'nombre' => $nombre,
                'nombre_comercial' => $nombreComercial !== '' ? $nombreComercial : $nombre,
                'cod_actividad' => $codActividad,
                'desc_actividad' => $descActividad,
                'departamento' => $departamento,
                'municipio' => $municipio,
                'distrito' => $distrito,
                'complemento' => $direccion,
                'telefono' => $telefono !== '' ? $telefono : null,
                'correo' => $correo !== '' ? $correo : null,
            ];

            $contribuyente = null;

            if ($this->selectedContribuyenteId !== null) {
                $contribuyente = ContribuyenteFrecuente::query()
                    ->where('establecimiento_id', $this->establishment()->getKey())
                    ->find($this->selectedContribuyenteId);
            }

            if ($contribuyente !== null) {
                $nitDuplicado = ContribuyenteFrecuente::query()
                    ->where('establecimiento_id', $this->establishment()->getKey())
                    ->where('id', '!=', $contribuyente->getKey())
                    ->pluck('nit')
                    ->contains(fn (mixed $existente): bool => preg_replace('/\D/', '', (string) $existente) === $nit);

                if ($nitDuplicado) {
                    $this->ccfModalError = 'Ya existe otro contribuyente frecuente con ese NIT en este establecimiento. Revisa el NIT o selecciona el contribuyente existente.';

                    return;
                }

                $contribuyente->fill(['nit' => $nit] + $atributos)->save();
            } else {
                $contribuyente = ContribuyenteFrecuente::query()->updateOrCreate(
                    [
                        'establecimiento_id' => $this->establishment()->getKey(),
                        'nit' => $nit,
                    ],
                    $atributos,
                );
            }

            $this->selectedContribuyenteId = $contribuyente->getKey();
            $this->ccf = $contribuyente->toReceptorArray();
        }

        if ($correo !== '') {
            $this->correoCliente = $correo;
        }

        $this->ccfModalError = null;
        $this->ccfModalAviso = null;
        $this->busquedaActividad = '';
        $this->mostrarBuscadorActividad = false;
        $this->ccfModalOpen = false;
        $this->feedback = null;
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

    public function charge(): void
    {
        try {
            $tarjeta = $this->metodoPago === MetodoPago::TARJETA->value
                ? ['aprobada' => $this->tarjetaAprobada]
                : null;

            $correoLimpio = trim($this->correoCliente);
            $datosFiscales = [
                'tipo_dte' => $this->tipoDte,
                'correo_cliente' => $correoLimpio !== '' ? $correoLimpio : null,
            ];

            if ($this->tipoDte === '03') {
                $errorActividadCcf = CatalogoActividadMh::validar(
                    trim((string) ($this->ccf['codActividad'] ?? '')),
                    trim((string) ($this->ccf['descActividad'] ?? '')),
                );

                if ($errorActividadCcf !== null) {
                    $this->feedback = $errorActividadCcf;

                    return;
                }

                $departamentoCcf = trim((string) ($this->ccf['departamento'] ?? ''));
                $municipioCcf = trim((string) ($this->ccf['municipio'] ?? ''));
                $distritoCcf = trim((string) ($this->ccf['distrito'] ?? ''));

                if (in_array('00', [$departamentoCcf, $municipioCcf, $distritoCcf], true)) {
                    $this->feedback = 'El CCF del POS atiende únicamente receptores nacionales; el código 00 (extranjeros) no está disponible.';

                    return;
                }

                if (! CatalogoGeoMh::existe($departamentoCcf, $municipioCcf, $distritoCcf, false)
                    || in_array('', [$departamentoCcf, $municipioCcf, $distritoCcf], true)) {
                    $this->feedback = 'Los datos geográficos del CCF no son válidos o están incompletos según el catálogo MH vigente. Revisa departamento, municipio y distrito.';

                    return;
                }

                $receptor = $this->ccf;
                if ($correoLimpio !== '') {
                    $receptor['correo'] = $correoLimpio;
                }
                $datosFiscales['receptor'] = $receptor;
            } elseif ($this->requiereIdentificacion) {
                $datosFiscales['receptor'] = [
                    'nombre' => trim($this->identificacionNombre),
                    'dui' => trim($this->identificacionDocumento),
                    'correo' => $correoLimpio !== '' ? $correoLimpio : null,
                ];
            }

            [, $comandaJobs, $ticketResult] = app(CobroService::class)->chargeAndSend(
                $this->pedido,
                MetodoPago::tryFrom($this->metodoPago) ?? MetodoPago::EFECTIVO,
                $this->metodoPago === MetodoPago::EFECTIVO->value ? $this->montoRecibido : null,
                auth()->user(),
                $tarjeta,
                $datosFiscales,
            );

            $ticketMessage = match ($ticketResult?->status) {
                QueueTicketResult::NO_PRINTER => ' No se imprimió el comprobante de pago: no hay impresora de ticket configurada.',
                QueueTicketResult::FAILED => ' No se pudo imprimir el comprobante de pago.',
                default => ' Comprobante de pago en cola de impresión.',
            };

            $kitchenMessage = $comandaJobs->isNotEmpty()
                ? ' Los productos pendientes se enviaron a cocina.'
                : ' La comanda ya estaba enviada.';

            session()->flash('pos_feedback', 'Pago registrado.'.$kitchenMessage.$ticketMessage);

            if ($this->pedido->mesa_id) {
                $nextMesaOrder = Pedido::query()
                    ->where('establecimiento_id', $this->establishment()->getKey())
                    ->where('mesa_id', $this->pedido->mesa_id)
                    ->where('id', '<>', $this->pedido->getKey())
                    ->where('estado_comercial', EstadoComercialPedido::PENDIENTE_COBRO->value)
                    ->orderBy('id')
                    ->first();

                if ($nextMesaOrder) {
                    session()->flash(
                        'pos_feedback',
                        'Cuenta '.$this->pedido->codigoCortoLabel().' cobrada.'.$ticketMessage.' Queda pendiente '.$nextMesaOrder->codigoCortoLabel().' en esta mesa.',
                    );
                    $this->redirect(ChargeOrder::getUrl(['pedido' => $nextMesaOrder->getKey()]));

                    return;
                }
            }

            $this->redirect(ServiceSelection::getUrl());
        } catch (ValidationException $exception) {
            $this->feedback = collect($exception->errors())->flatten()->first() ?? 'No se pudo registrar el pago.';
        } catch (\Throwable $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    /**
     * @return Collection<int, ContribuyenteFrecuente>
     */
    public function getContribuyentesSugeridosProperty(): Collection
    {
        $establishmentId = $this->establishment()->getKey();

        if (trim($this->busquedaContribuyente) === '') {
            return ContribuyenteFrecuente::query()
                ->where('establecimiento_id', $establishmentId)
                ->orderBy('nombre')
                ->limit(5)
                ->get();
        }

        return ContribuyenteFrecuente::buscar($establishmentId, $this->busquedaContribuyente, 6);
    }

    public function getCcfCompletoProperty(): bool
    {
        foreach (['nit', 'nrc', 'nombre', 'codActividad', 'descActividad', 'departamento', 'municipio', 'distrito', 'direccion'] as $field) {
            if (trim((string) ($this->ccf[$field] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public function getDepartamentosCcfProperty(): array
    {
        return CatalogoGeoMh::departamentos();
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public function getMunicipiosCcfProperty(): array
    {
        return CatalogoGeoMh::municipios(trim((string) ($this->ccf['departamento'] ?? '')));
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public function getDistritosCcfProperty(): array
    {
        return CatalogoGeoMh::distritos(
            trim((string) ($this->ccf['departamento'] ?? '')),
            trim((string) ($this->ccf['municipio'] ?? '')),
        );
    }

    public function getCatalogoGeoVersionProperty(): string
    {
        return CatalogoGeoMh::version();
    }

    /**
     * @return list<array{codigo: string, nombre: string, etiqueta: string}>
     */
    public function getActividadesCcfProperty(): array
    {
        return CatalogoActividadMh::buscar($this->busquedaActividad, CatalogoActividadMh::LIMITE_BUSQUEDA_DEFECTO);
    }

    public function getActividadesCcfTotalProperty(): int
    {
        return CatalogoActividadMh::coincidencias($this->busquedaActividad);
    }

    public function getActividadesCcfTruncadasProperty(): bool
    {
        return $this->actividadesCcfTotal > count($this->actividadesCcf);
    }

    /**
     * @return array{codigo: string, nombre: string, oficial: string, etiqueta: string}|null
     */
    public function getActividadCcfSeleccionadaProperty(): ?array
    {
        $codigo = trim((string) ($this->ccf['codActividad'] ?? ''));
        $oficial = CatalogoActividadMh::descripcion($codigo);

        if ($oficial === null) {
            return null;
        }

        $descripcionGuardada = trim((string) ($this->ccf['descActividad'] ?? ''));

        return [
            'codigo' => $codigo,
            'nombre' => $descripcionGuardada !== '' ? $descripcionGuardada : $oficial,
            'oficial' => $oficial,
            'etiqueta' => CatalogoActividadMh::etiqueta($codigo, $descripcionGuardada !== '' ? $descripcionGuardada : $oficial),
        ];
    }

    public function getActividadCcfDescripcionOficialProperty(): ?string
    {
        return CatalogoActividadMh::descripcion(trim((string) ($this->ccf['codActividad'] ?? '')));
    }

    public function getActividadCcfDescripcionDistintaProperty(): bool
    {
        $oficial = $this->actividadCcfDescripcionOficial;

        return $oficial !== null && trim((string) ($this->ccf['descActividad'] ?? '')) !== $oficial;
    }

    public function getCatalogoActividadVersionProperty(): string
    {
        return CatalogoActividadMh::version();
    }

    public function getRequiereIdentificacionProperty(): bool
    {
        if ($this->tipoDte === '03') {
            return false;
        }

        $umbral = (float) config('fiscal.umbral_identificacion', 0);

        return $this->total > CobroService::ART119_UMBRAL_USD
            || ($umbral > 0 && $this->total >= $umbral);
    }

    public function getActiveDetailsProperty()
    {
        return $this->pedido->detalles
            ->where('estado_linea', EstadoLineaPedido::ACTIVA)
            ->values();
    }

    public function getSubtotalProperty(): float
    {
        return round((float) $this->activeDetails->sum(
            fn ($detalle): float => (float) $detalle->precio_unitario * (int) $detalle->cantidad,
        ), 2);
    }

    public function getDescuentoMontoProperty(): float
    {
        return $this->pedido->descuentoMonto();
    }

    public function getPropinaActivaProperty(): bool
    {
        return $this->pedido->propinaActiva();
    }

    public function getPropinaMontoProperty(): float
    {
        return $this->pedido->propinaMonto();
    }

    public function getTotalProperty(): float
    {
        return round(max(0.0, $this->subtotal - $this->descuentoMonto) + $this->propinaMonto, 2);
    }

    public function getChangeProperty(): float
    {
        if ($this->metodoPago !== MetodoPago::EFECTIVO->value || ! is_numeric($this->montoRecibido)) {
            return 0.00;
        }

        return max(0, round((float) $this->montoRecibido - $this->total, 2));
    }

    public function getIsReadyToChargeProperty(): bool
    {
        return $this->activeDetails->isNotEmpty();
    }

    public function getCanSubmitPaymentProperty(): bool
    {
        if (! $this->isReadyToCharge) {
            return false;
        }

        if ($this->metodoPago === MetodoPago::TARJETA->value) {
            return $this->tarjetaAprobada;
        }

        return true;
    }

    public function getMontosRapidosProperty(): array
    {
        $montos = app(ConfiguracionService::class)->get('pos.montos_rapidos_efectivo', [1, 5, 10, 20, 50]);

        return collect($montos)
            ->filter(fn (mixed $monto): bool => is_numeric($monto))
            ->map(fn (mixed $monto): string => number_format((float) $monto, 2, '.', ''))
            ->values()
            ->all();
    }

    public function getSimboloMonedaProperty(): string
    {
        return (string) app(ConfiguracionService::class)->get('moneda.simbolo', '$');
    }

    public function comboLineSummary($line): string
    {
        return app(OrderLinePresenter::class)->comboSummary($line);
    }

    public function abrirModalSeparar(): void
    {
        if (! $this->canSplitOrder) {
            return;
        }

        $this->splitQuantities = [];
        foreach ($this->activeDetails as $line) {
            $this->splitQuantities[(int) $line->getKey()] = 0;
        }

        $this->splitClienteNombre = '';
        $this->splitModalError = null;
        $this->splitModalOpen = true;
    }

    public function cerrarModalSeparar(): void
    {
        $this->splitModalOpen = false;
        $this->splitModalError = null;
    }

    public function incrementarSplit(int $detalleId): void
    {
        $line = $this->activeDetails->firstWhere('id', $detalleId);
        if (! $line) {
            return;
        }

        $actual = (int) ($this->splitQuantities[$detalleId] ?? 0);
        if ($actual < (int) $line->cantidad) {
            $this->splitQuantities[$detalleId] = $actual + 1;
        }
        $this->splitModalError = null;
    }

    public function decrementarSplit(int $detalleId): void
    {
        $actual = (int) ($this->splitQuantities[$detalleId] ?? 0);
        $this->splitQuantities[$detalleId] = max(0, $actual - 1);
        $this->splitModalError = null;
    }

    public function alternarLineaSplit(int $detalleId): void
    {
        $line = $this->activeDetails->firstWhere('id', $detalleId);
        if (! $line) {
            return;
        }

        $actual = (int) ($this->splitQuantities[$detalleId] ?? 0);
        $this->splitQuantities[$detalleId] = $actual === (int) $line->cantidad ? 0 : (int) $line->cantidad;
        $this->splitModalError = null;
    }

    public function confirmarSeparar(bool $irACobrarNueva = true): void
    {
        $this->splitModalError = null;

        try {
            $nuevoPedido = app(PedidoService::class)->splitOrder(
                $this->pedido,
                $this->splitQuantities,
                auth()->user(),
                $this->splitClienteNombre,
            );

            if ($irACobrarNueva) {
                $this->redirect(ChargeOrder::getUrl(['pedido' => $nuevoPedido->getKey()]));

                return;
            }

            $this->splitModalOpen = false;
            $this->splitQuantities = [];
            $this->splitClienteNombre = '';
            $this->lastSplitPedidoId = $nuevoPedido->getKey();
            $this->lastSplitPedidoCodigo = $nuevoPedido->codigo_corto;
            $this->refreshPedido();
            $this->montoRecibido = $this->metodoPago === MetodoPago::TARJETA->value
                ? number_format($this->total, 2, '.', '')
                : '';
            $this->preCuentaFeedback = 'Cuenta separada correctamente (Orden #'.$nuevoPedido->codigo_corto.').';
        } catch (ValidationException $exception) {
            $this->splitModalError = collect($exception->errors())->flatten()->first() ?? 'No se pudo separar la cuenta.';
        } catch (\Throwable $exception) {
            $this->splitModalError = $exception->getMessage();
        }
    }

    public function getCanSplitOrderProperty(): bool
    {
        return (int) $this->activeDetails->sum('cantidad') >= 2;
    }

    public function getSplitSelectedUnitsProperty(): int
    {
        return (int) array_sum(array_map('intval', $this->splitQuantities));
    }

    public function getSplitTotalUnitsProperty(): int
    {
        return (int) $this->activeDetails->sum('cantidad');
    }

    public function getSplitSubtotalProperty(): float
    {
        $sum = 0.0;
        foreach ($this->activeDetails as $line) {
            $qty = (int) ($this->splitQuantities[(int) $line->getKey()] ?? 0);
            if ($qty > 0) {
                $sum += (float) $line->precio_unitario * $qty;
            }
        }

        return round($sum, 2);
    }

    public function getOtherMesaOrdersProperty()
    {
        if (! $this->pedido->mesa_id) {
            return collect();
        }

        return Pedido::query()
            ->where('establecimiento_id', $this->establishment()->getKey())
            ->where('mesa_id', $this->pedido->mesa_id)
            ->where('id', '<>', $this->pedido->getKey())
            ->whereIn('estado_comercial', [
                EstadoComercialPedido::ABIERTO->value,
                EstadoComercialPedido::PENDIENTE_COBRO->value,
            ])
            ->with([
                'pedidoOrigen:id,codigo_corto',
                'detalles' => fn ($q) => $q->where('estado_linea', EstadoLineaPedido::ACTIVA->value),
            ])
            ->orderBy('id')
            ->get();
    }

    public function getHasPendingKitchenLinesProperty(): bool
    {
        return $this->activeDetails->contains(fn ($line): bool => $line->tanda_id === null);
    }

    private function depurarCcfSeleccionado(): ?string
    {
        $avisos = [];

        $departamento = trim((string) ($this->ccf['departamento'] ?? ''));
        $municipio = trim((string) ($this->ccf['municipio'] ?? ''));
        $distrito = trim((string) ($this->ccf['distrito'] ?? ''));

        if ($departamento !== '' || $municipio !== '' || $distrito !== '') {
            $teniaExtranjero = in_array('00', [$departamento, $municipio, $distrito], true);
            $depurado = CatalogoGeoMh::depurar($departamento, $municipio, $distrito);

            $this->ccf['departamento'] = $depurado['departamento'];
            $this->ccf['municipio'] = $depurado['municipio'];
            $this->ccf['distrito'] = $depurado['distrito'];

            if ($depurado['primer_nivel_invalido'] !== null) {
                $detalle = match ($depurado['primer_nivel_invalido']) {
                    'departamento' => 'Se limpiaron departamento, municipio y distrito.',
                    'municipio' => 'Se limpiaron municipio y distrito.',
                    'distrito' => 'Se limpió el distrito.',
                    default => 'Se limpiaron los códigos geográficos inválidos.',
                };

                $notaExtranjero = $teniaExtranjero
                    ? ' El código 00 (extranjeros) no está disponible para CCF en este POS.'
                    : '';

                $avisos[] = 'El contribuyente frecuente tenía códigos geográficos anteriores al catálogo MH vigente. '
                    .$detalle.$notaExtranjero.' Los demás datos fiscales se conservaron; selecciona los códigos vigentes.';
            }
        }

        $avisoActividad = $this->depurarActividadCcfFrecuente();

        if ($avisoActividad !== null) {
            $avisos[] = $avisoActividad;
        }

        return $avisos !== [] ? implode(' ', $avisos) : null;
    }

    private function depurarActividadCcfFrecuente(): ?string
    {
        $codActividad = trim((string) ($this->ccf['codActividad'] ?? ''));
        $descActividad = trim((string) ($this->ccf['descActividad'] ?? ''));

        if ($codActividad === '' && $descActividad === '') {
            return null;
        }

        if ($codActividad === '' || ! CatalogoActividadMh::existe($codActividad)) {
            $codigoMostrar = $codActividad !== '' ? $codActividad : '(vacío)';
            $this->ccf['codActividad'] = '';
            $this->ccf['descActividad'] = '';

            return "El código de actividad económica '{$codigoMostrar}' del contribuyente frecuente no existe en el catálogo MH CAT-019 vigente. Se limpiaron código y descripción; selecciona una actividad válida.";
        }

        $descripcionOficial = (string) CatalogoActividadMh::descripcion($codActividad);

        if ($descActividad !== $descripcionOficial) {
            $descripcionMostrada = $descActividad !== '' ? "'{$descActividad}'" : '(vacía)';

            return "El código de actividad {$codActividad} existe en CAT-019, pero la descripción guardada {$descripcionMostrada} no coincide con la oficial. Descripción oficial propuesta: '{$descripcionOficial}'. Aplícala explícitamente o selecciona otra actividad.";
        }

        return null;
    }

    private function avisoActividadCcfActual(): ?string
    {
        $codActividad = trim((string) ($this->ccf['codActividad'] ?? ''));
        $descActividad = trim((string) ($this->ccf['descActividad'] ?? ''));

        if ($codActividad === '' && $descActividad === '') {
            return null;
        }

        if ($codActividad === '' || ! CatalogoActividadMh::existe($codActividad)) {
            $codigoMostrar = $codActividad !== '' ? $codActividad : '(vacío)';

            return "El código de actividad económica '{$codigoMostrar}' no existe en el catálogo MH CAT-019 vigente. Selecciona una actividad válida.";
        }

        $descripcionOficial = (string) CatalogoActividadMh::descripcion($codActividad);

        if ($descActividad !== $descripcionOficial) {
            $descripcionMostrada = $descActividad !== '' ? "'{$descActividad}'" : '(vacía)';

            return "El código de actividad {$codActividad} existe en CAT-019, pero la descripción guardada {$descripcionMostrada} no coincide con la oficial. Descripción oficial propuesta: '{$descripcionOficial}'. Aplícala explícitamente o selecciona otra actividad.";
        }

        return null;
    }

    /**
     * @return array<string, ?string>
     */
    private function emptyCcf(): array
    {
        return [
            'nit' => '',
            'nrc' => '',
            'nombre' => '',
            'nombreComercial' => '',
            'codActividad' => '',
            'descActividad' => '',
            'departamento' => '',
            'municipio' => '',
            'distrito' => '',
            'direccion' => '',
            'telefono' => '',
            'correo' => null,
        ];
    }

    private function refreshPedido(): void
    {
        $this->pedido->refresh()->load([
            'mesa',
            'pedidoOrigen:id,codigo_corto',
            'detalles.producto',
            'detalles.combo',
            'detalles.tanda',
        ]);
    }
}
