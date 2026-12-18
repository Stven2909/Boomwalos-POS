<?php

use App\Contracts\EstablishmentContextInterface;
use App\Models\Pedido;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Se conservan los grupos web y api predeterminados de Laravel.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! $request->isMethod('GET')
                || $request->is('api/*')
                || $request->expectsJson()
                || $request->header('X-Livewire')
                || ! $request->hasSession()
                || ! Auth::check()
                || ! $request->routeIs(
                    'filament.admin.pages.pos.orden.*',
                    'filament.admin.pages.pos.cobro.*',
                )) {
                return null;
            }

            $pedidoParam = $request->route('pedido');

            if (! is_numeric($pedidoParam)) {
                return null;
            }

            try {
                $user = Auth::user();

                $canAccessPage = $request->routeIs('filament.admin.pages.pos.cobro.*')
                    ? $user?->can('crear_pedido') && $user?->can('cobrar_pedido')
                    : $user?->can('crear_pedido');

                if (! $canAccessPage) {
                    return null;
                }

                $pedidoExists = Pedido::query()
                    ->whereKey((int) $pedidoParam)
                    ->exists();

                // Si el pedido existe (aunque sea de otra sucursal) se conserva el
                // 404 amigable y no se revela su existencia.
                if ($pedidoExists) {
                    return null;
                }

                if (app(EstablishmentContextInterface::class)->currentOrNull() === null) {
                    return null;
                }

                return redirect()
                    ->route('filament.admin.pages.pos.pedidos')
                    ->with(
                        'pos_feedback',
                        'La orden que intentabas abrir ya no existe. Puede haber sido descartada, eliminada o cobrada en otra pantalla.',
                    );
            } catch (\Throwable) {
                return null;
            }
        });
    })->create();
