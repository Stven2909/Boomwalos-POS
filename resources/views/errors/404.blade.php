@php
    $appName = trim((string) config('app.name', 'POS')) ?: 'POS';
    $brandName = $appName;
    $fallbackLogo = asset('images/favicon.png');
    $logoUrl = $fallbackLogo;
    $faviconUrl = $fallbackLogo;

    try {
        $branding = app(\App\Contracts\BrandingServiceInterface::class);
        $resolvedName = trim((string) $branding->displayName());

        if ($resolvedName !== '') {
            $brandName = $resolvedName;
        }

        $logoUrl = $branding->logoUrl() ?: $fallbackLogo;
        $faviconUrl = $branding->faviconUrl() ?: $fallbackLogo;
    } catch (\Throwable) {
        // La página 404 nunca debe fallar por sesión, base de datos o contexto ausente.
        $brandName = $appName;
        $logoUrl = $fallbackLogo;
        $faviconUrl = $fallbackLogo;
    }

    $homeUrl = url('/admin');
    $posUrl = url('/admin/pos/servicio');
    $ordersUrl = url('/admin/pos/pedidos');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Página no encontrada · {{ $brandName }}</title>
    <link rel="icon" href="{{ $faviconUrl }}">
    <style>
        :root {
            color-scheme: light;
            --bw-primary: #6B4E63;
            --bw-primary-soft: #f4ecf3;
            --bw-accent: #ff7338;
            --bw-bg: #f8f7fa;
            --bw-surface: #ffffff;
            --bw-border: #ded9e1;
            --bw-text: #202027;
            --bw-text-muted: #797482;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        html {
            min-width: 320px;
            background: var(--bw-bg);
        }

        body {
            margin: 0;
            background: var(--bw-bg);
            color: var(--bw-text);
            font-family: 'Manrope', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .bw-error-page {
            display: flex;
            min-height: 100dvh;
            flex-direction: column;
        }

        .bw-error-header {
            display: flex;
            min-height: 74px;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            border-bottom: 1px solid #e9e5ea;
            background: var(--bw-surface);
            padding: 12px 28px;
        }

        .bw-error-brand {
            display: inline-flex;
            min-width: 0;
            align-items: center;
            gap: 11px;
            color: var(--bw-text);
            text-decoration: none;
        }

        .bw-error-logo {
            width: 46px;
            height: 36px;
            flex: 0 0 auto;
            object-fit: contain;
        }

        .bw-error-brand-name {
            overflow: hidden;
            font-size: 16px;
            font-weight: 800;
            letter-spacing: 0.055em;
            line-height: 1.2;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .bw-error-header-code {
            flex: 0 0 auto;
            color: var(--bw-text-muted);
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }

        .bw-error-main {
            display: grid;
            flex: 1;
            place-items: center;
            padding: 44px 24px 68px;
        }

        .bw-error-card {
            width: min(100%, 720px);
            border: 1px solid var(--bw-border);
            border-radius: 24px;
            background: var(--bw-surface);
            padding: clamp(28px, 5vw, 54px);
            box-shadow: 0 18px 50px rgba(107, 78, 99, 0.10);
            text-align: center;
        }

        .bw-error-number {
            color: var(--bw-primary);
            font-size: clamp(68px, 15vw, 118px);
            font-weight: 800;
            letter-spacing: -0.055em;
            line-height: 0.95;
        }

        .bw-error-kicker {
            margin: 20px 0 0;
            color: var(--bw-accent);
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 0.12em;
            text-transform: uppercase;
        }

        .bw-error-card h1 {
            margin: 10px 0 0;
            font-size: clamp(28px, 4.5vw, 40px);
            font-weight: 800;
            letter-spacing: -0.025em;
            line-height: 1.12;
        }

        .bw-error-copy {
            max-width: 52ch;
            margin: 16px auto 0;
            color: #5b5663;
            font-size: 16px;
            line-height: 1.65;
        }

        .bw-error-hint {
            max-width: 52ch;
            margin: 12px auto 0;
            color: var(--bw-text-muted);
            font-size: 14px;
            line-height: 1.6;
        }

        .bw-error-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 12px;
            margin-top: 30px;
        }

        .bw-error-button {
            display: inline-flex;
            min-height: 48px;
            align-items: center;
            justify-content: center;
            border: 1px solid #d7d0da;
            border-radius: 12px;
            background: var(--bw-surface);
            padding: 0 22px;
            color: var(--bw-primary);
            font-size: 14px;
            font-weight: 800;
            line-height: 1.2;
            text-decoration: none;
            transition: background-color 150ms ease, border-color 150ms ease, color 150ms ease, transform 150ms ease;
        }

        .bw-error-button:hover {
            border-color: var(--bw-primary);
            background: var(--bw-primary-soft);
        }

        .bw-error-button.is-primary {
            border-color: var(--bw-primary);
            background: var(--bw-primary);
            color: #ffffff;
        }

        .bw-error-button.is-primary:hover {
            border-color: #58404f;
            background: #58404f;
        }

        .bw-error-button.is-ghost {
            border-color: transparent;
            background: transparent;
            color: #5b5663;
        }

        .bw-error-button.is-ghost:hover {
            background: var(--bw-primary-soft);
            color: var(--bw-primary);
        }

        .bw-error-button:focus-visible,
        .bw-error-brand:focus-visible {
            outline: 3px solid var(--bw-accent);
            outline-offset: 3px;
        }

        .bw-error-button:active {
            transform: translateY(1px);
        }

        @media (max-width: 640px) {
            .bw-error-header {
                padding: 12px 18px;
            }

            .bw-error-brand-name {
                font-size: 14px;
            }

            .bw-error-header-code {
                display: none;
            }

            .bw-error-main {
                padding: 28px 16px 44px;
            }

            .bw-error-card {
                border-radius: 20px;
            }

            .bw-error-actions {
                flex-direction: column;
            }

            .bw-error-button {
                width: 100%;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .bw-error-button {
                transition: none;
            }
        }
    </style>
</head>
<body>
    <div class="bw-error-page">
        <header class="bw-error-header">
            <a class="bw-error-brand" href="{{ $homeUrl }}" aria-label="{{ $brandName }} — Ir al inicio">
                <img class="bw-error-logo" src="{{ $logoUrl }}" alt="">
                <span class="bw-error-brand-name">{{ mb_strtoupper($brandName) }}</span>
            </a>
            <span class="bw-error-header-code">Error 404</span>
        </header>

        <main class="bw-error-main">
            <section class="bw-error-card" aria-labelledby="error-title">
                <div class="bw-error-number" aria-hidden="true">404</div>
                <p class="bw-error-kicker">Error 404</p>
                <h1 id="error-title">No encontramos esta página</h1>
                <p class="bw-error-copy">
                    La dirección cambió o el registro ya no está disponible. Revisa el enlace o vuelve a una de las secciones principales.
                </p>
                <p class="bw-error-hint">
                    Si intentabas abrir una orden, puede haber sido descartada, cobrada o cerrada en otra pantalla.
                </p>
                <nav class="bw-error-actions" aria-label="Acciones disponibles">
                    <a class="bw-error-button is-primary" href="{{ $posUrl }}">Ir al Punto de Venta</a>
                    <a class="bw-error-button" href="{{ $ordersUrl }}">Ver pedidos</a>
                    <a class="bw-error-button is-ghost" href="{{ $homeUrl }}">Ir al inicio</a>
                </nav>
            </section>
        </main>
    </div>
</body>
</html>
