<?php

namespace App\Http\Controllers\Informes;

use App\Contracts\EstablishmentContextInterface;
use App\Http\Controllers\Controller;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\SesionCaja;
use App\Services\ReportesService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SalesReportPdfController extends Controller
{
    public function __construct(
        private readonly ReportesService $reportesService,
        private readonly EstablishmentContextInterface $establishmentContext,
    ) {}

    public function download(Request $request): Response
    {
        $user = $request->user();

        abort_unless(
            $user !== null && ($user->can('ver_reportes') || $user->can('cerrar_caja')),
            403,
            'No tienes permisos para descargar comprobantes de informes.',
        );

        $validated = $request->validate([
            'sesion_caja_id' => ['nullable', 'integer'],
            'fecha_inicio' => ['required_without:sesion_caja_id', 'nullable', 'date'],
            'fecha_fin' => ['required_without:sesion_caja_id', 'nullable', 'date', 'after_or_equal:fecha_inicio'],
            'establecimiento_id' => ['nullable', 'integer'],
        ]);

        if (! empty($validated['sesion_caja_id'])) {
            $sesion = SesionCaja::query()
                ->with(['establecimiento', 'usuarioApertura', 'usuarioCierre', 'gastos.usuario'])
                ->findOrFail((int) $validated['sesion_caja_id']);

            if (! $this->establishmentContext->canAccess((int) $sesion->establecimiento_id)) {
                abort(403, 'No tienes acceso a este establecimiento.');
            }

            $porSesion = $this->reportesService->resumenFinancieroPorSesion($sesion);
            $desde = ($sesion->fecha_apertura ?? now())->copy();
            $hasta = ($sesion->fecha_cierre ?? now())->copy();
            $financiero = $porSesion['financiero'];
            $metodosPago = $porSesion['metodos_pago'];
            $topProductos = $porSesion['top_productos'];
            $sesiones = collect([$sesion]);
            $establecimiento = $sesion->establecimiento;
            $configEstId = (int) $sesion->establecimiento_id;
            $filename = sprintf('comprobante-turno-%d-%s.pdf', $sesion->getKey(), $desde->format('Ymd'));
        } else {
            $desde = Carbon::parse($validated['fecha_inicio'])->startOfDay();
            $hasta = Carbon::parse($validated['fecha_fin'])->endOfDay();

            // Si es cajero (sin ver_reportes), solo puede descargar el comprobante diario (un solo día).
            if (! $user->can('ver_reportes')) {
                abort_unless(
                    $desde->isSameDay($hasta),
                    403,
                    'Solo puedes descargar el comprobante PDF de la venta diaria.',
                );
            }

            $establecimientoId = isset($validated['establecimiento_id']) && $validated['establecimiento_id'] !== ''
                ? (int) $validated['establecimiento_id']
                : null;

            if ($establecimientoId !== null && ! $this->establishmentContext->canAccess($establecimientoId)) {
                abort(403, 'No tienes acceso a este establecimiento.');
            }

            $financiero = $this->reportesService->resumenFinanciero($desde, $hasta, $establecimientoId);
            $metodosPago = $this->reportesService->ventasPorMetodoPago($desde, $hasta, $establecimientoId)->toArray();
            $topProductos = $this->reportesService->topProductos($desde, $hasta, $establecimientoId, 15)->toArray();
            $sesiones = $this->reportesService->sesionesCerradas($desde, $hasta, $establecimientoId);

            $establecimiento = $establecimientoId !== null
                ? Establecimiento::query()->find($establecimientoId)
                : null;

            $configEstId = $establecimientoId ?? $user->establecimiento_id;
            $filename = sprintf('comprobante-ventas-%s-%s.pdf', $desde->format('Ymd'), $hasta->format('Ymd'));
        }

        $configFiscal = ConfiguracionFiscal::query()
            ->when($configEstId !== null, fn ($q) => $q->where('establecimiento_id', $configEstId))
            ->first()
            ?? ConfiguracionFiscal::query()->first();

        $html = view('printing.sales-report-pdf', [
            'desde' => $desde,
            'hasta' => $hasta,
            'financiero' => $financiero,
            'metodosPago' => $metodosPago,
            'topProductos' => $topProductos,
            'sesiones' => $sesiones,
            'establecimiento' => $establecimiento,
            'configFiscal' => $configFiscal,
            'usuario' => $user,
            'generadoAt' => now()->setTimezone('America/El_Salvador')->format('d/m/Y H:i:s'),
        ])->render();

        $pdfBinary = $this->renderPdf($html);

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    private function renderPdf(string $html): string
    {
        $fontDir = storage_path('fonts');
        if (! is_dir($fontDir)) {
            @mkdir($fontDir, 0777, true);
        }
        if (! is_writable($fontDir)) {
            $fontDir = sys_get_temp_dir();
        }

        $pdfBinary = '';

        if (class_exists(Pdf::class)) {
            try {
                $pdf = Pdf::loadHTML($html)
                    ->setPaper('letter', 'portrait')
                    ->setOptions([
                        'font_dir' => $fontDir,
                        'font_cache' => $fontDir,
                        'temp_dir' => sys_get_temp_dir(),
                        'chroot' => base_path(),
                        'enable_remote' => false,
                        'default_font' => 'DejaVu Sans',
                        'isHtml5ParserEnabled' => true,
                    ]);

                $pdfBinary = (string) $pdf->output();
            } catch (\Throwable) {
                $pdfBinary = '';
            }
        }

        if ($pdfBinary === '') {
            $options = new Options;
            $options->set('fontDir', $fontDir);
            $options->set('fontCache', $fontDir);
            $options->set('tempDir', sys_get_temp_dir());
            $options->set('chroot', base_path());
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');
            $options->set('isHtml5ParserEnabled', true);

            $dompdf = new Dompdf($options);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('letter', 'portrait');
            $dompdf->render();

            $pdfBinary = (string) $dompdf->output();
        }

        return $pdfBinary;
    }
}
