<?php

namespace App\Application\Printing;

use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\User;
use Carbon\Carbon;

class RenderSalesReportTicket
{
    private const WIDTH = 42;

    /**
     * Renderiza el comprobante térmico 80mm del informe de ventas y cuadre de caja.
     *
     * @param  array<string, mixed>  $financiero
     * @param  array<int, array<string, mixed>>  $topProductos
     */
    public function render(
        Carbon $desde,
        Carbon $hasta,
        array $financiero,
        array $topProductos,
        ?Establecimiento $establecimiento,
        ?ConfiguracionFiscal $configFiscal,
        User $actor,
    ): string {
        $sep = str_repeat('-', self::WIDTH);
        $sepDouble = str_repeat('=', self::WIDTH);

        $razonSocial = strtoupper(trim((string) ($configFiscal?->razon_social ?: 'INVERSIONES TICAS S. A. DE C. V.')));
        $nombreComercial = trim((string) ($configFiscal?->nombre_comercial ?: $establecimiento?->nombre ?: 'Los Boomwalos Restaurante'));
        $nit = trim((string) ($configFiscal?->nit ?? ''));
        $sucursalLabel = $establecimiento?->nombre ?? 'Todas las sucursales';
        $generado = now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i');

        $lines = [
            $sepDouble,
            $this->center($razonSocial),
        ];

        if ($nombreComercial !== '' && strtoupper($nombreComercial) !== $razonSocial) {
            $lines[] = $this->center($nombreComercial);
        }

        if ($nit !== '') {
            $lines[] = $this->center('NIT: '.$nit);
        }

        $lines[] = $sepDouble;
        $lines[] = $this->center('COMPROBANTE DE INFORME DE VENTAS');
        $lines[] = $this->center('RESPALDO INTERNO DE CUADRE');
        $lines[] = $sep;
        $lines[] = 'Periodo: '.$desde->format('d/m/Y').' al '.$hasta->format('d/m/Y');
        $lines[] = 'Sucursal: '.$sucursalLabel;
        $lines[] = 'Generado: '.$generado;
        $lines[] = 'Emitido por: '.($actor->nombre ?? $actor->email);
        $lines[] = $sep;

        $lines[] = 'RESUMEN DE VENTAS';
        $lines[] = $this->row('Ventas brutas:', $this->money((float) ($financiero['ventas_brutas'] ?? 0)));
        $lines[] = $this->row('Descuentos aplicados:', '-'.$this->money((float) ($financiero['total_descuentos'] ?? 0)));
        $lines[] = $this->row('VENTAS NETAS:', $this->money((float) ($financiero['ventas_netas'] ?? 0)));
        if ((float) ($financiero['total_propinas'] ?? 0) > 0) {
            $lines[] = $this->row('(+) Propinas:', '+'.$this->money((float) $financiero['total_propinas']));
            $lines[] = $this->row('TOTAL COBRADO:', $this->money((float) ($financiero['total_cobrado'] ?? $financiero['ventas_netas'] ?? 0)));
        }
        $lines[] = $sep;
        $lines[] = $this->row('  Efectivo:', $this->money((float) ($financiero['ventas_efectivo'] ?? 0)));
        $lines[] = $this->row('  Tarjeta:', $this->money((float) ($financiero['ventas_tarjeta'] ?? 0)));
        $lines[] = $this->row('Pedidos cobrados:', (string) ((int) ($financiero['cantidad_pedidos'] ?? 0)));
        $lines[] = $this->row('Ticket promedio:', $this->money((float) ($financiero['ticket_promedio'] ?? 0)));
        $lines[] = $this->row('Pedidos anulados:', (string) ((int) ($financiero['pedidos_anulados'] ?? 0)));
        $lines[] = $sep;

        $lines[] = 'CAJA, EFECTIVO Y GASTOS';
        $lines[] = $this->row('Cierres de caja:', (string) ((int) ($financiero['sesiones_cerradas'] ?? 0)));
        $lines[] = $this->row('Fondo inicial caja:', $this->money((float) ($financiero['total_fondo_inicial'] ?? 0)));
        $lines[] = $this->row('Ventas en efectivo:', $this->money((float) ($financiero['ventas_efectivo'] ?? 0)));
        $lines[] = $this->row('(-) Gastos de caja:', '-'.$this->money((float) ($financiero['total_gastos'] ?? 0)));
        $lines[] = $this->row('Efectivo + caja neto:', $this->money((float) ($financiero['efectivo_mas_caja'] ?? 0)));
        $lines[] = $sep;
        $lines[] = $this->row('Esperado en cierres:', $this->money((float) ($financiero['total_efectivo_esperado'] ?? 0)));
        $lines[] = $this->row('Contado en cierres:', $this->money((float) ($financiero['total_efectivo_contado'] ?? 0)));

        $diferencia = (float) ($financiero['total_diferencia'] ?? 0);
        $diffSign = $diferencia > 0 ? '+' : ($diferencia < 0 ? '-' : '');
        $lines[] = $this->row('Diferencia acumulada:', $diffSign.$this->money(abs($diferencia)));

        $gastos = $financiero['gastos'] ?? [];
        if (count($gastos) > 0) {
            $lines[] = $sep;
            $lines[] = 'DETALLE DE GASTOS';

            foreach (array_slice($gastos, 0, 20) as $gasto) {
                $concepto = trim((string) ($gasto['concepto'] ?? 'Gasto'));
                $monto = $this->money((float) ($gasto['monto'] ?? 0));
                $lines[] = $this->row($this->truncate($concepto, 28), $monto);
            }

            if (count($gastos) > 20) {
                $lines[] = '... y '.(count($gastos) - 20).' gasto(s) mas (ver PDF).';
            }
        }

        if (count($topProductos) > 0) {
            $lines[] = $sep;
            $lines[] = 'TOP PRODUCTOS';

            foreach (array_slice($topProductos, 0, 5) as $prod) {
                $nombre = (int) ($prod['cantidad_vendida'] ?? 0).'x '.trim((string) ($prod['nombre'] ?? 'Producto'));
                $monto = $this->money((float) ($prod['monto_total'] ?? 0));
                $lines[] = $this->row($this->truncate($nombre, 28), $monto);
            }
        }

        $lines[] = $sepDouble;
        $lines[] = '';
        $lines[] = 'Elaborado: _______________________________';
        $lines[] = '';
        $lines[] = 'Revisado:  _______________________________';
        $lines[] = $sep;
        $lines[] = $this->center('DOCUMENTO INTERNO DE CONTROL');

        return implode("\n", $lines);
    }

    private function center(string $text): string
    {
        $trimmed = trim($text);
        $len = mb_strlen($trimmed);

        if ($len >= self::WIDTH) {
            return mb_substr($trimmed, 0, self::WIDTH);
        }

        $pad = (int) floor((self::WIDTH - $len) / 2);

        return str_repeat(' ', $pad).$trimmed;
    }

    private function row(string $left, string $right): string
    {
        $leftLen = mb_strlen($left);
        $rightLen = mb_strlen($right);
        $spaces = max(1, self::WIDTH - $leftLen - $rightLen);

        return $left.str_repeat(' ', $spaces).$right;
    }

    private function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, max(1, $max - 1)).'.';
    }

    private function money(float $amount): string
    {
        return '$'.number_format($amount, 2, '.', ',');
    }
}
