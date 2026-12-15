<?php

namespace App\Filament\Pages\Cash;

use App\Contracts\EstablishmentContextInterface;
use App\Filament\Pages\Dashboard;
use App\Models\GastoCaja;
use App\Models\SesionCaja;
use App\Services\CierreCajaService;
use App\Services\Gaveta\RegistradoraSincronizacionService;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class CloseSession extends Page
{
    protected static ?string $slug = 'caja/cerrar';

    protected static ?string $title = 'Cerrar turno';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.admin.pages.cash.close-session';

    public string $efectivoContado = '0.00';

    public ?string $feedback = null;

    public bool $hasPendingOrders = false;

    public bool $gavetaCerrada = false;

    /** @var array<int, array{concepto: string, monto: string, observacion: string}> */
    public array $gastos = [];

    public string $nuevoGastoConcepto = '';

    public string $nuevoGastoMonto = '';

    public ?string $gastoError = null;

    public function getRequerirConfirmacionGavetaProperty(): bool
    {
        return app(RegistradoraSincronizacionService::class)->requiereConfirmacionCierre();
    }

    public static function canAccess(): bool
    {
        return auth()->check() && auth()->user()->can('cerrar_caja');
    }

    public function mount(): void
    {
        if (! $this->activeSession() && ! session()->has('turno_cerrado')) {
            $this->redirect(Dashboard::getUrl());
        }
    }

    public function getHasActiveSessionProperty(): bool
    {
        return $this->activeSession() !== null;
    }

    public function getOperationContextProperty(): string
    {
        $establishment = app(EstablishmentContextInterface::class)->currentOrNull();
        $session = $this->activeSession();

        return mb_strtoupper($establishment?->nombre ?? 'SUCURSAL')
            .($session ? ' · TURNO #'.$session->getKey() : ' · TURNO CERRADO');
    }

    public function getResumenProperty(): array
    {
        $sesion = $this->activeSession();

        return $sesion
            ? app(CierreCajaService::class)->calcularResumen($sesion, $this->gastos)
            : [
                'monto_inicial' => '0.00',
                'total_efectivo' => '0.00',
                'total_tarjeta' => '0.00',
                'total_ventas' => '0.00',
                'total_gastos' => '0.00',
                'efectivo_esperado' => '0.00',
            ];
    }

    public function agregarGasto(): void
    {
        $concepto = trim($this->nuevoGastoConcepto);
        $rawMonto = trim($this->nuevoGastoMonto);

        if (mb_strlen($concepto) < 2) {
            $this->gastoError = 'Escribe el concepto del gasto (mínimo 2 caracteres).';

            return;
        }

        if ($rawMonto === '' || ! preg_match('/^\d+(\.\d{1,2})?$/', $rawMonto) || (float) $rawMonto <= 0) {
            $this->gastoError = 'Escribe un monto válido mayor a $0.00.';

            return;
        }

        $this->gastos[] = [
            'concepto' => mb_substr($concepto, 0, 150),
            'monto' => bcadd($rawMonto, '0', 2),
            'observacion' => '',
        ];

        $this->nuevoGastoConcepto = '';
        $this->nuevoGastoMonto = '';
        $this->gastoError = null;
    }

    public function quitarGasto(int $index): void
    {
        if (isset($this->gastos[$index])) {
            unset($this->gastos[$index]);
            $this->gastos = array_values($this->gastos);
        }
        $this->gastoError = null;
    }

    public function getEfectivoEsperadoProperty(): string
    {
        return $this->resumen['efectivo_esperado'];
    }

    /**
     * @return array<int, array{id: int, concepto: string, monto: string, hora: string, usuario: string}>
     */
    public function getGastosRegistradosProperty(): array
    {
        $sesion = $this->activeSession();
        if (! $sesion) {
            return [];
        }

        return GastoCaja::query()
            ->where('sesion_caja_id', $sesion->getKey())
            ->with('usuario')
            ->orderBy('created_at')
            ->get()
            ->map(fn (GastoCaja $g): array => [
                'id' => $g->getKey(),
                'concepto' => $g->concepto,
                'monto' => bcadd((string) $g->monto, '0', 2),
                'hora' => $g->created_at?->setTimezone('America/El_Salvador')->format('H:i') ?? '',
                'usuario' => $g->usuario?->nombre ?? '',
            ])
            ->all();
    }

    public function getDailyPdfUrlProperty(): string
    {
        $sesion = $this->activeSession();

        if ($sesion) {
            return route('informes.ventas.comprobante-pdf', [
                'sesion_caja_id' => $sesion->getKey(),
            ]);
        }

        $hoy = now()->format('Y-m-d');

        return route('informes.ventas.comprobante-pdf', array_filter([
            'fecha_inicio' => $hoy,
            'fecha_fin' => $hoy,
            'establecimiento_id' => app(EstablishmentContextInterface::class)->idOrNull(),
        ], fn ($v): bool => $v !== null && $v !== ''));
    }

    public function getHasConteoProperty(): bool
    {
        $contado = trim($this->efectivoContado);

        return $contado !== '' && preg_match('/^\d+(\.\d{1,2})?$/', $contado) > 0;
    }

    public function getDiferenciaProperty(): string
    {
        if (! $this->hasConteo) {
            return '0.00';
        }

        return bcsub(bcadd(trim($this->efectivoContado), '0', 2), $this->efectivoEsperado, 2);
    }

    public function closeSession(): void
    {
        $this->hasPendingOrders = false;
        $this->validate([
            'efectivoContado' => ['required', 'regex:/^\d+(\.\d{1,2})?$/'],
        ], [
            'efectivoContado.required' => 'Escribe el monto contado en efectivo.',
            'efectivoContado.regex' => 'El monto contado debe ser numérico con hasta dos decimales.',
        ]);

        $sesion = $this->activeSession();

        if (! $sesion) {
            $this->redirect(Dashboard::getUrl());

            return;
        }

        if ($this->requerirConfirmacionGaveta && ! $this->gavetaCerrada) {
            $this->feedback = 'Confirma que cerraste la gaveta de dinero y resguardaste el efectivo antes de firmar el cierre.';

            return;
        }

        try {
            app(CierreCajaService::class)->cerrar($sesion, $this->efectivoContado, auth()->user(), $this->gastos);
        } catch (ValidationException|AuthorizationException $exception) {
            $this->hasPendingOrders = $exception instanceof ValidationException
                && array_key_exists('pedidos_abiertos', $exception->errors());
            $this->feedback = $exception instanceof AuthorizationException
                ? $exception->getMessage()
                : collect($exception->errors())->flatten()->first() ?? 'No se pudo cerrar la caja.';

            return;
        }

        Filament::auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        $this->redirect(Filament::getLoginUrl());
    }

    public function money(string $amount): string
    {
        $value = (float) $amount;

        if ($value < 0) {
            return '-$'.number_format(abs($value), 2, '.', ',');
        }

        return '$'.number_format($value, 2, '.', ',');
    }

    private function activeSession(): ?SesionCaja
    {
        $establishmentId = app(EstablishmentContextInterface::class)->idOrNull();

        return $establishmentId
            ? SesionCaja::query()
                ->where('establecimiento_id', $establishmentId)
                ->whereNull('fecha_cierre')
                ->latest('id')
                ->first()
            : null;
    }
}
