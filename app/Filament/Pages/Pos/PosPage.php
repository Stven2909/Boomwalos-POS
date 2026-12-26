<?php

namespace App\Filament\Pages\Pos;

use App\Contracts\EstablishmentContextInterface;
use App\Filament\Pages\Cash\OpenSession;
use App\Filament\Pages\EstablishmentSelection;
use App\Models\Establecimiento;
use App\Models\SesionCaja;
use App\Services\Gaveta\RegistradoraSincronizacionService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

abstract class PosPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    private bool $cashSessionLoaded = false;

    private ?int $cashSessionBranchId = null;

    private ?SesionCaja $cachedCashSession = null;

    public static function canAccess(): bool
    {
        return auth()->check() && auth()->user()->can('crear_pedido');
    }

    protected function ensureCashSession(): bool
    {
        $context = app(EstablishmentContextInterface::class);

        if ($context->idOrNull() === null) {
            if ($context->accessible()->count() > 1) {
                $this->redirect(EstablishmentSelection::getUrl());
            } else {
                abort(403, 'No tienes acceso a ninguna sucursal.');
            }

            return false;
        }

        if ($this->activeCashSession()) {
            return true;
        }

        $this->redirect(OpenSession::getUrl());

        return false;
    }

    protected function activeCashSession(): ?SesionCaja
    {
        $establishmentId = app(EstablishmentContextInterface::class)->idOrNull();

        if (! $establishmentId) {
            return null;
        }

        if ($this->cashSessionLoaded && $this->cashSessionBranchId === $establishmentId) {
            return $this->cachedCashSession;
        }

        $this->cashSessionBranchId = $establishmentId;
        $this->cashSessionLoaded = true;

        return $this->cachedCashSession = SesionCaja::query()
            ->where('establecimiento_id', $establishmentId)
            ->whereNull('fecha_cierre')
            ->latest('id')
            ->first();
    }

    protected function establishment(): Establecimiento
    {
        return app(EstablishmentContextInterface::class)->current();
    }

    protected function establishmentOrNull(): ?Establecimiento
    {
        return app(EstablishmentContextInterface::class)->currentOrNull();
    }

    protected function actorName(): string
    {
        return mb_strtoupper(auth()->user()?->getFilamentName() ?? 'USUARIO');
    }

    protected function operationContext(): string
    {
        $establishment = $this->establishmentOrNull();
        $session = $this->activeCashSession();

        if (! $establishment) {
            return 'SUCURSAL SIN SELECCIONAR';
        }

        return mb_strtoupper($establishment->nombre)
            .($session ? ' · TURNO #'.$session->getKey() : ' · SIN TURNO');
    }

    protected function money(float|int|string $amount): string
    {
        return '$'.number_format((float) $amount, 2, '.', ',');
    }

    public function abrirGaveta(): void
    {
        $establishment = $this->establishmentOrNull();

        if (! $establishment) {
            Notification::make()
                ->danger()
                ->title('Configura la sucursal antes de abrir la gaveta.')
                ->send();

            return;
        }

        $resultado = app(RegistradoraSincronizacionService::class)
            ->abrirManual($establishment->getKey(), auth()->user());

        if ($resultado['pulso']) {
            Notification::make()
                ->success()
                ->title('La gaveta de dinero se abrió.')
                ->send();
        } else {
            Notification::make()
                ->title($resultado['mensaje'])
                ->send();
        }
    }
}
