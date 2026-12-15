<?php

namespace App\Http\Controllers\Informes;

use App\Contracts\EstablishmentContextInterface;
use App\Http\Controllers\Controller;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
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

        abort_unless($user !== null && $user->can('ver_reportes'), 403, 'No tienes permisos para descargar comprobantes de informes.');

        $validated = $request->validate([
            'fecha_inicio' => ['required', 'date'],
            'fecha_fin' => ['required', 'date', 'after_or_equal:fecha_inicio'],
            'establecimiento_id' => ['nullable', 'integer'],
        ]);

        $desde = Carbon::parse($validated['fecha_inicio'])->startOfDay();
        $hasta = Carbon::parse($validated['fecha_fin'])->endOfDay();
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
        $filename = sprintf('comprobante-ventas-%s-%s.pdf', $desde->format('Ymd'), $hasta->format('Ymd'));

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
