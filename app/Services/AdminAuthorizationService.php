<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AdminAuthorizationService
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 300;

    /**
     * Resuelve qué administrador autoriza una acción restringida en el POS.
     * Si el usuario actual ya tiene el permiso, autoriza directamente.
     * Si no, exige credenciales válidas (usuario o correo + PIN/contraseña)
     * de un usuario con rol administrador que posea el permiso requerido,
     * con límite de intentos fallidos para prevenir fuerza bruta.
     */
    public function resolveAuthorizer(
        User $actor,
        string $permission,
        ?string $adminIdentifier = null,
        ?string $adminPin = null,
        ?int $establecimientoId = null,
    ): User {
        if ($actor->can($permission)) {
            return $actor;
        }

        $identifier = trim((string) $adminIdentifier);
        $pin = (string) ($adminPin ?? '');

        if ($identifier === '' || trim($pin) === '') {
            throw ValidationException::withMessages([
                'admin_auth' => 'Esta acción requiere autorización de un administrador. Ingresa el usuario/código y PIN de administrador.',
            ]);
        }

        $throttleKey = 'pos-admin-pin:'.$actor->getKey().':'.strtolower($identifier);
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'admin_auth' => "Demasiados intentos fallidos de PIN de administrador. Espera {$seconds} segundos e intenta de nuevo.",
            ]);
        }

        $admin = User::query()
            ->where(function ($query) use ($identifier): void {
                $query->where('usuario', $identifier)
                    ->orWhere('email', $identifier);
            })
            ->first();

        if (! $admin || ! Hash::check($pin, (string) $admin->password)) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'admin_auth' => 'Credenciales de administrador inválidas.',
            ]);
        }

        if (! $admin->hasRole('administrador') || ! $admin->can($permission)) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'admin_auth' => 'El usuario ingresado no tiene permisos de administrador para autorizar esta acción.',
            ]);
        }

        if ($establecimientoId !== null && ! $admin->canAccessEstablishment($establecimientoId)) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'admin_auth' => 'El administrador no tiene acceso a esta sucursal.',
            ]);
        }

        RateLimiter::clear($throttleKey);

        return $admin;
    }
}
