<?php

namespace App\Application\Printing;

use App\Models\ConfiguracionFiscal;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\SesionCaja;
use App\Models\User;

class RenderCorteCaja
{
    private const TZ = 'America/El_Salvador';

    public function render(SesionCaja $sesion, ?User $actor): string
    {
        $sesion->loadMissing(['establecimiento', 'usuarioApertura', 'usuarioCierre', 'gastos']);

        $configFiscal = ConfiguracionFiscal::query()
            ->where('establecimiento_id', $sesion->establecimiento_id)
            ->first();

        $razonSocial = mb_strtoupper(trim((string) ($configFiscal?->razon_social ?: 'INVERSIONES TICAS S. A. DE C. V.')));
        $nombreSucursal = mb_strtoupper(trim((string) ($sesion->establecimiento?->nombre ?? 'POS')));

        $lineas = [];
        $lineas[] = $razonSocial;
        if ($nombreSucursal !== '' && $nombreSucursal !== $razonSocial) {
            $lineas[] = $nombreSucursal;
        }
        $lineas[] = 'CORTE DE CAJA';
        $lineas[] = 'TURNO #'.$sesion->getKey();
        $lineas[] = 'Fecha: '.now()->setTimezone(self::TZ)->format('d/m/Y H:i');
        $lineas[] = str_repeat('-', 32);

        $pedidoIds = Pago::query()
            ->where('sesion_caja_id', $sesion->getKey())
            ->pluck('pedido_id')
            ->filter()
            ->unique()
            ->all();

        $totalPropinas = $pedidoIds !== []
            ? round((float) Pedido::query()->whereIn('id', $pedidoIds)->sum('propina_monto'), 2)
            : 0.0;

        $lineas[] = 'Monto inicial      $'.number_format((float) $sesion->monto_inicial, 2);
        $lineas[] = 'Ventas efectivo    $'.number_format((float) $sesion->total_efectivo, 2);
        $lineas[] = 'Ventas tarjeta     $'.number_format((float) $sesion->total_tarjeta, 2);
        $lineas[] = 'TOTAL COBRADO      $'.number_format((float) $sesion->total_ventas, 2);
        if ($totalPropinas > 0.0) {
            $lineas[] = '  (Incl. propinas) $'.number_format($totalPropinas, 2);
        }
        $lineas[] = 'Gastos caja       -$'.number_format((float) ($sesion->total_gastos ?? 0), 2);
        $lineas[] = 'Efectivo esperado  $'.number_format((float) $sesion->efectivo_esperado, 2);
        $lineas[] = 'Efectivo contado   $'.number_format((float) $sesion->efectivo_contado, 2);
        $lineas[] = 'DIFERENCIA         $'.number_format((float) $sesion->diferencia, 2);

        if ($sesion->gastos->isNotEmpty()) {
            $lineas[] = str_repeat('-', 32);
            $lineas[] = 'DETALLE DE GASTOS';
            foreach ($sesion->gastos as $gasto) {
                $lineas[] = '- '.mb_substr((string) $gasto->concepto, 0, 20).' -$'.number_format((float) $gasto->monto, 2);
            }
        }

        $lineas[] = str_repeat('-', 32);
        $lineas[] = 'Apertura: '.($sesion->usuarioApertura?->getFilamentName() ?? '');
        $lineas[] = 'Cierre:   '.($sesion->usuarioCierre?->getFilamentName() ?? ($actor?->getFilamentName() ?? ''));
        $lineas[] = '';
        $lineas[] = 'CIERRE REGISTRADO';

        return implode("\n", $lineas)."\n";
    }
}
