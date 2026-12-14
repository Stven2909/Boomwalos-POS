<?php

namespace Tests\Feature;

use App\Application\Printing\QueueCustomerTicket;
use App\Application\Printing\RenderCustomerTicket;
use App\Application\Printing\ReprintDte;
use App\Application\Printing\ReprintTicket;
use App\Enums\EstadoVentaFiscal;
use App\Enums\MetodoPago;
use App\Enums\TipoImpresora;
use App\Enums\TipoPedido;
use App\Models\Categoria;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\Impresora;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\User;
use App\Models\VentaFiscalPos;
use App\Services\CobroService;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class QueueCustomerTicketTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Establecimiento $establishment;

    private Producto $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->cashier = User::factory()->create([
            'usuario' => '31',
            'password' => '1234',
            'nombre' => 'Lucía García',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Pupusería Demo',
            'direccion' => 'Dirección de prueba',
        ]);

        $category = Categoria::create(['nombre' => 'Bebidas']);
        $this->product = Producto::create([
            'categoria_id' => $category->getKey(),
            'nombre' => 'Limonada fresca',
            'precio' => 4,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => 0,
            'fecha_apertura' => now(),
        ]);

        Impresora::create([
            'nombre' => 'Cocina',
            'tipo' => TipoImpresora::COMANDA,
            'activa' => true,
            'establecimiento_id' => $this->establishment->getKey(),
            'configuracion' => ['driver' => 'queue'],
        ]);

        Impresora::create([
            'nombre' => 'Ticket',
            'tipo' => TipoImpresora::TICKET,
            'activa' => true,
            'configuracion' => ['driver' => 'queue'],
        ]);
    }

    public function test_charge_creates_ticket_job_with_pending_status(): void
    {
        $pedido = $this->chargedOrder();

        $ticket = $pedido->trabajosImpresion()
            ->where('tipo_trabajo', 'TICKET')
            ->first();

        $this->assertNotNull($ticket);
        $this->assertFalse((bool) $ticket->es_reimpresion);
        $this->assertNotNull($ticket->original_uid);
        $this->assertSame('PENDIENTE', $ticket->estado->value);
    }

    public function test_charge_creates_comanda_job_alongside_ticket(): void
    {
        $pedido = $this->chargedOrder();

        $comanda = $pedido->trabajosImpresion()
            ->where('tipo_trabajo', 'COMANDA')
            ->first();

        $this->assertNotNull($comanda);
        $this->assertSame('PENDIENTE', $comanda->estado->value);
    }

    public function test_ticket_content_includes_order_lines_totals_and_cashier(): void
    {
        $pedido = $this->chargedOrder(MetodoPago::EFECTIVO, '10.00');

        $contenido = $pedido->trabajosImpresion()
            ->where('tipo_trabajo', 'TICKET')
            ->value('contenido');

        $this->assertStringContainsString('PUPUSERÍA DEMO', $contenido);
        $this->assertStringContainsString('COMPROBANTE DE PAGO', $contenido);
        $this->assertStringContainsString('DOCUMENTO NO FISCAL', $contenido);
        $this->assertStringContainsString('Transmisión: Previa / Normal', $contenido);
        $this->assertStringContainsString('PARA LLEVAR · MOSTRADOR', $contenido);
        $this->assertStringContainsString('1 x Limonada fresca', $contenido);
        $this->assertStringContainsString('TOTAL  $4.00', $contenido);
        $this->assertStringContainsString('PAGO   Efectivo', $contenido);
        $this->assertStringContainsString('RECIBIDO $10.00', $contenido);
        $this->assertStringContainsString('CAMBIO  $6.00', $contenido);
        $this->assertStringContainsString('Lucía García', $contenido);
        $this->assertStringContainsString('FACTURA ELECTRONICA EN PROCESO', $contenido);
        $this->assertStringContainsString('Factura emitida · Descárgala con este QR', $contenido);
        $this->assertStringNotContainsString('SOLICITA TU FACTURA EN EL PORTAL', $contenido);
        $this->assertStringNotContainsString('TICKET DE CLIENTE', $contenido);
    }

    public function test_ticket_copy_is_unified_for_cash_and_card_and_delegates_to_single_renderer(): void
    {
        $tarjeta = $this->chargedOrder(MetodoPago::TARJETA);
        $tarjeta->loadMissing(['mesa', 'detalles.producto', 'detalles.combo', 'detalles.detallePedidoNotas.notaCocina']);

        $contenidoTarjeta = app(QueueCustomerTicket::class)->renderContent($tarjeta, $tarjeta->pago, $this->cashier);

        $this->assertStringContainsString('COMPROBANTE DE PAGO', $contenidoTarjeta);
        $this->assertStringContainsString('DOCUMENTO NO FISCAL', $contenidoTarjeta);
        $this->assertStringContainsString('FACTURA ELECTRONICA EN PROCESO', $contenidoTarjeta);
        $this->assertStringNotContainsString('SOLICITA TU FACTURA EN EL PORTAL', $contenidoTarjeta);

        $efectivo = $this->chargedOrder(MetodoPago::EFECTIVO, '10.00');
        $efectivo->loadMissing(['mesa', 'detalles.producto', 'detalles.combo', 'detalles.detallePedidoNotas.notaCocina']);

        $contenidoEfectivo = app(QueueCustomerTicket::class)->renderContent($efectivo, $efectivo->pago, $this->cashier);
        $contenidoDirecto = app(RenderCustomerTicket::class)->render($efectivo, $efectivo->pago, $this->cashier);

        $this->assertSame($contenidoDirecto, $contenidoEfectivo);
        $this->assertStringContainsString('FACTURA ELECTRONICA EN PROCESO', $contenidoEfectivo);
        $this->assertStringNotContainsString('SOLICITA TU FACTURA EN EL PORTAL', $contenidoEfectivo);
    }

    public function test_comprobante_incluye_emisor_nit_config_portal_url_y_correo_solo_si_el_cliente_lo_dio(): void
    {
        config(['fiscal.portal_url' => 'https://portal-test.boomwalos.example']);

        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'nit' => '06141601141064',
            'fiscal_habilitada' => false,
            'intentos_maximos' => 3,
        ]);

        $service = app(PedidoService::class);
        $pedidoConCorreo = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $service->addProduct($pedidoConCorreo, $this->product, $this->cashier);
        app(CobroService::class)->charge(
            $pedidoConCorreo,
            MetodoPago::EFECTIVO,
            '10.00',
            $this->cashier,
            null,
            ['correo_cliente' => 'cliente@example.com'],
        );

        $contenido = $pedidoConCorreo->trabajosImpresion()
            ->where('tipo_trabajo', 'TICKET')
            ->value('contenido');

        $this->assertStringContainsString('Emisor: INVERSIONES TICAS S. A. DE C. V.', $contenido);
        $this->assertStringContainsString('NIT: 06141601141064', $contenido);
        $this->assertStringContainsString('Transmisión: Previa / Normal', $contenido);
        $this->assertStringContainsString('Se enviará a: cliente@example.com', $contenido);
        $this->assertStringContainsString('https://portal-test.boomwalos.example', $contenido);
        $this->assertStringNotContainsString('Número de control', $contenido);
    }

    public function test_reprint_dte_encola_representacion_grafica_solo_para_dte_sellado(): void
    {
        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'nit' => '06141601141064',
            'ambiente' => '01',
            'fiscal_habilitada' => false,
            'intentos_maximos' => 3,
        ]);

        $pedido = $this->chargedOrder(MetodoPago::EFECTIVO, '10.00');

        $ventaPendiente = VentaFiscalPos::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'pedido_id' => $pedido->getKey(),
            'pago_id' => $pedido->pago->getKey(),
            'referencia' => $pedido->numero_seguimiento,
            'monto_total' => '4.00',
            'metodo_pago' => 'EFECTIVO',
            'estado' => EstadoVentaFiscal::NO->value,
        ]);

        try {
            app(ReprintDte::class)->handle($ventaPendiente, $this->cashier);
            $this->fail('No debió permitir reimprimir un DTE sin sellar.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('venta', $e->errors());
        }

        $ventaPendiente->update([
            'estado' => EstadoVentaFiscal::SINCRONIZADO->value,
            'codigo_generacion' => '11111111-2222-3333-4444-555555555555',
            'numero_control' => 'DTE-01-M001P001-000000000000010',
            'sello_recepcion' => '2026SELLO0000000000000000000000000000010',
            'fecha_emision' => now(),
        ]);

        $result = app(ReprintDte::class)->handle($ventaPendiente->fresh(), $this->cashier, 'Cliente sin celular');

        $this->assertNotNull($result->trabajo);
        $this->assertTrue((bool) $result->trabajo->es_reimpresion);
        $this->assertSame('Cliente sin celular', $result->trabajo->motivo_reimpresion);
        $this->assertStringContainsString('REPRESENTACIÓN GRÁFICA DTE', (string) $result->trabajo->contenido);
        $this->assertStringContainsString('INVERSIONES TICAS S. A. DE C. V.', (string) $result->trabajo->contenido);
        $this->assertStringContainsString('NIT: 06141601141064', (string) $result->trabajo->contenido);
        $this->assertStringContainsString('DTE-01-M001P001-000000000000010', (string) $result->trabajo->contenido);
        $this->assertStringContainsString('2026SELLO0000000000000000000000000000010', (string) $result->trabajo->contenido);
        $this->assertStringContainsString('admin.factura.gob.sv/consultaPublica', (string) $result->trabajo->contenido);
    }

    public function test_reprint_dte_usa_created_at_cuando_fecha_emision_es_null_en_ventas_pasadas(): void
    {
        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'nit' => '06141601141064',
            'ambiente' => '01',
            'codigo_establecimiento' => 'M001',
            'codigo_punto_venta' => 'P001',
            'fiscal_habilitada' => true,
        ]);

        $pedido = $this->chargedOrder();

        $venta = VentaFiscalPos::where('pago_id', $pedido->pago->getKey())->firstOrFail();

        VentaFiscalPos::query()
            ->whereKey($venta->getKey())
            ->update([
                'estado' => EstadoVentaFiscal::SINCRONIZADO->value,
                'codigo_generacion' => '22222222-3333-4444-5555-666666666666',
                'numero_control' => 'DTE-01-M001P001-000000000000001',
                'sello_recepcion' => '2026SELLO0000000000000000000000000000001',
                'fecha_emision' => null,
                'created_at' => '2026-10-18 14:30:00',
            ]);

        $result = app(ReprintDte::class)->handle($venta->fresh(), $this->cashier, 'Reimpresión posterior');

        $contenido = (string) $result->trabajo?->contenido;
        $this->assertStringContainsString('fechaEmi=2026-10-18', $contenido);
        $this->assertStringContainsString('18/10/2026', $contenido);
    }

    public function test_charge_without_printers_creates_error_jobs(): void
    {
        Impresora::query()->delete();

        $pedido = $this->chargedOrder();

        $this->assertDatabaseCount('trabajo_impresion', 2);
        $this->assertDatabaseHas('trabajo_impresion', [
            'pedido_id' => $pedido->getKey(),
            'tipo_trabajo' => 'COMANDA',
            'estado' => 'ERROR',
        ]);
        $this->assertDatabaseHas('trabajo_impresion', [
            'pedido_id' => $pedido->getKey(),
            'tipo_trabajo' => 'TICKET',
            'estado' => 'ERROR',
        ]);
    }

    public function test_reprint_creates_a_reimpresion_job_linked_to_the_original(): void
    {
        $pedido = $this->chargedOrder();

        $original = $pedido->trabajosImpresion()
            ->where('tipo_trabajo', 'TICKET')
            ->where('es_reimpresion', false)
            ->firstOrFail();

        $result = app(ReprintTicket::class)->handle($pedido, $this->cashier, 'Cliente lo perdió');

        $this->assertTrue((bool) $result->trabajo->es_reimpresion);
        $this->assertSame($original->getKey(), $result->trabajo->reimpresion_de_id);
        $this->assertNotNull($result->trabajo->original_uid);
        $this->assertSame('Cliente lo perdió', $result->trabajo->motivo_reimpresion);
        $this->assertSame($this->cashier->getKey(), $result->trabajo->usuario_reimpresion_id);
        $this->assertSame($original->contenido, $result->trabajo->contenido);
        $this->assertSame(2, $pedido->trabajosImpresion()->where('tipo_trabajo', 'TICKET')->count());
    }

    public function test_reprint_without_ticket_printer_returns_no_printer(): void
    {
        Impresora::where('tipo', TipoImpresora::TICKET->value)->delete();

        $pedido = $this->chargedOrder();

        $result = app(ReprintTicket::class)->handle($pedido, $this->cashier);

        $this->assertNull($result->trabajo);
    }

    private function chargedOrder(MetodoPago $metodo = MetodoPago::TARJETA, ?string $monto = null): Pedido
    {
        $service = app(PedidoService::class);
        $pedido = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $service->addProduct($pedido, $this->product, $this->cashier);
        $tarjeta = $metodo === MetodoPago::TARJETA ? ['aprobada' => true, 'referencia' => 'TEST-REF'] : null;
        app(CobroService::class)->charge($pedido, $metodo, $monto, $this->cashier, $tarjeta);

        return $pedido->fresh(['pago']);
    }
}
