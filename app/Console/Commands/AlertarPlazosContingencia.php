<?php

namespace App\Console\Commands;

use App\Enums\EstadoVentaFiscal;
use App\Models\ColaVentaFiscal;
use App\Models\EventoAuditoria;
use App\Models\User;
use App\Models\VentaFiscalPos;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Monitorea los plazos legales de contingencia DTE (Normativa v2.0 Regla 14):
 * - >= 18 h: alerta preventiva (próximo a límite de 24 h para Evento de Contingencia).
 * - >= 24 h: plazo de transmisión del Evento de Contingencia vencido.
 * - >= 72 h (> 3 días): límite de transmisión del DTE vencido; presentar Informe
 *   Técnico ante DGII y ejecutar `posfact:contingencia:informe-presentado {codigoGeneracion}`
 *   en ST_ApiFact.
 */
class AlertarPlazosContingencia extends Command
{
    protected $signature = 'fiscal:contingencia:alertar';

    protected $description = 'Genera alertas por ventas en contingencia que superan los plazos legales de 18 h, 24 h o 72 h (Informe Técnico).';

    public const UMBRAL_PREVENTIVO_H = 18;

    public const UMBRAL_EVENTO_H = 24;

    public const UMBRAL_INFORME_TECNICO_H = 72;

    public function handle(): int
    {
        $ahora = now();
        $conteos = [
            'preventiva_18h' => 0,
            'evento_24h' => 0,
            'informe_72h' => 0,
        ];

        $colas = ColaVentaFiscal::query()
            ->with('ventaFiscalPos.pedido')
            ->where('contingencia', true)
            ->whereHas('ventaFiscalPos', fn ($query) => $query->where('estado', '!=', EstadoVentaFiscal::SINCRONIZADO->value))
            ->get();

        foreach ($colas as $cola) {
            $venta = $cola->ventaFiscalPos;
            if (! $venta instanceof VentaFiscalPos) {
                continue;
            }

            $inicio = $cola->contingencia_desde ?? $venta->fecha_emision ?? $cola->created_at;
            if (! $inicio instanceof Carbon) {
                continue;
            }

            $horas = (int) floor($inicio->diffInHours($ahora, false));
            if ($horas < self::UMBRAL_PREVENTIVO_H) {
                continue;
            }

            [$nivel, $tipoEvento, $logMethod, $mensaje] = $this->clasificar($venta, $horas);
            $conteos[$nivel]++;

            $yaRegistrada = EventoAuditoria::query()
                ->where('entidad_tipo', VentaFiscalPos::class)
                ->where('entidad_id', $venta->getKey())
                ->where('tipo_evento', $tipoEvento)
                ->exists();

            if ($yaRegistrada) {
                continue;
            }

            $contexto = [
                'venta_fiscal_pos_id' => $venta->getKey(),
                'referencia' => $venta->referencia,
                'codigo_generacion' => $venta->codigo_generacion,
                'horas_en_contingencia' => $horas,
                'contingencia_desde' => $inicio->toIso8601String(),
                'accion_recomendada' => $nivel === 'informe_72h'
                    ? sprintf(
                        'Posible Informe Técnico ante DGII (> 72 h). En ST_ApiFact, identificar el Evento de Contingencia que agrupa el DTE %s (dte_events.codigo_generacion) y ejecutar: php artisan posfact:contingencia:informe-presentado {codigoEvento}',
                        $venta->codigo_generacion ?: $venta->referencia,
                    )
                    : 'Restablecer enlace con ApiFact y verificar php artisan schedule:run / worker de cola.',
            ];

            Log::{$logMethod}($mensaje, $contexto);

            $actorId = $venta->pedido?->usuario_id ?? User::query()->value('id');
            if ($actorId !== null) {
                EventoAuditoria::create([
                    'entidad_tipo' => VentaFiscalPos::class,
                    'entidad_id' => $venta->getKey(),
                    'usuario_id' => $actorId,
                    'tipo_evento' => $tipoEvento,
                    'payload' => $contexto,
                ]);
            }
        }

        $totalAlertas = array_sum($conteos);

        if ($totalAlertas === 0) {
            $this->info('Sin ventas en contingencia fuera de plazo.');
        } else {
            $this->warn(sprintf(
                'Alertas de contingencia activas — 18h: %d | 24h: %d | 72h (Informe Técnico): %d',
                $conteos['preventiva_18h'],
                $conteos['evento_24h'],
                $conteos['informe_72h'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function clasificar(VentaFiscalPos $venta, int $horas): array
    {
        $ref = $venta->codigo_generacion ?: $venta->referencia;

        if ($horas >= self::UMBRAL_INFORME_TECNICO_H) {
            return [
                'informe_72h',
                'contingencia_alerta_72h_informe_tecnico',
                'critical',
                "Contingencia > 72 h ({$horas} h) para {$ref}: presentar Informe Técnico ante DGII y marcar en ST_ApiFact.",
            ];
        }

        if ($horas >= self::UMBRAL_EVENTO_H) {
            return [
                'evento_24h',
                'contingencia_alerta_24h',
                'error',
                "Contingencia >= 24 h ({$horas} h) para {$ref}: plazo del Evento de Contingencia superado.",
            ];
        }

        return [
            'preventiva_18h',
            'contingencia_alerta_18h',
            'warning',
            "Contingencia >= 18 h ({$horas} h) para {$ref}: próximo al límite reglamentario de 24 h.",
        ];
    }
}
