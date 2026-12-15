<?php

namespace Tests\Feature\Pos;

use App\Application\Printing\RenderCustomerTicket;
use App\Application\Printing\RenderDteTicket;
use App\Contracts\EstablishmentContextInterface;
use App\Enums\AreaPreparacion;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoLineaPedido;
use App\Enums\EstadoVentaFiscal;
use App\Enums\MetodoPago;
use App\Enums\TipoPedido;
use App\Enums\TipoTrabajoImpresion;
use App\Filament\Pages\Cash\CloseSession;
use App\Filament\Pages\Informes\VentasReport;
use App\Filament\Pages\Pos\ChargeOrder;
use App\Models\Categoria;
use App\Models\ColaVentaFiscal;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\GastoCaja;
use App\Models\Impresora;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\VentaFiscalPos;
use App\Services\CierreCajaService;
use App\Services\CobroService;
use App\Services\PedidoService;
use App\Services\ReportesService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class OperacionAvanzadaPosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cashier;

    private Establecimiento $establishment;

    private Producto $pupusa;

    private Producto $bebida;

    private SesionCaja $sesion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->establishment = Establecimiento::create([
            'nombre' => 'Los Boomwalos Restaurante',
            'direccion' => 'Los Planes de Renderos',
        ]);

        $this->admin = User::factory()->create([
            'nombre' => 'Jefe Admin',
            'usuario' => 'admin01',
            'password' => '1234',
        ]);
        $this->admin->assignRole('administrador');
        $this->admin->establecimientos()->attach($this->establishment->getKey());

        $this->cashier = User::factory()->create([
            'nombre' => 'Cajero Turno',
            'usuario' => 'caj01',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');
        $this->cashier->establecimientos()->attach($this->establishment->getKey());

        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());
        $this->actingAs($this->cashier);

        $this->sesion = SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => '50.00',
            'fecha_apertura' => now(),
        ]);

        Impresora::create([
            'nombre' => 'RECIBOS',
            'tipo' => 'TICKET',
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
            'configuracion' => ['driver' => 'queue'],
        ]);

        Impresora::create([
            'nombre' => 'PUPUSAS',
            'tipo' => 'COMANDA',
            'area' => AreaPreparacion::PUPUSAS->value,
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
            'configuracion' => ['driver' => 'queue'],
        ]);

        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'nombre_comercial' => 'Los Boomwalos Restaurante',
            'nit' => '06141601141064',
            'codigo_establecimiento' => 'M001',
            'codigo_punto_venta' => 'P001',
            'fiscal_habilitada' => true,
            'cliente_key' => 'est-op',
            'cliente_secret' => 'secret-op',
            'intentos_maximos' => 3,
        ]);

        $catPupusas = Categoria::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nombre' => 'Pupusas',
            'area' => AreaPreparacion::PUPUSAS->value,
            'activa' => true,
        ]);

        $this->pupusa = Producto::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'categoria_id' => $catPupusas->getKey(),
            'nombre' => 'Pupusa revuelta',
            'precio' => 5.00,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        $this->bebida = Producto::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'categoria_id' => $catPupusas->getKey(),
            'nombre' => 'Horchata grande',
            'precio' => 2.50,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        config(['fiscal.url' => 'http://127.0.0.1:1', 'fiscal.probe_timeout' => 1]);
    }

    public function test_tickets_muestran_razon_social_inversiones_ticas_en_encabezado(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $cobroService = app(CobroService::class);

        $pedido = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $pedidoService->addProduct($pedido, $this->pupusa, $this->cashier);
        $pago = $cobroService->charge($pedido->fresh(), MetodoPago::EFECTIVO, '10.00', $this->cashier);

        $ticketTexto = app(RenderCustomerTicket::class)->render($pedido->fresh(), $pago, $this->cashier);
        $lineas = explode("\n", $ticketTexto);

        $this->assertStringContainsString('INVERSIONES TICAS S. A. DE C. V.', $lineas[0]);
        $this->assertStringContainsString('NIT: 06141601141064', $ticketTexto);

        $venta = VentaFiscalPos::query()->where('pedido_id', $pedido->getKey())->firstOrFail();
        $venta->update([
            'estado' => EstadoVentaFiscal::SINCRONIZADO,
            'codigo_generacion' => '11111111-2222-4333-8444-555555555555',
            'numero_control' => 'DTE-01-M001P001-000000000000099',
            'sello_recepcion' => 'SELLO-TEST-99',
        ]);

        $dteTexto = app(RenderDteTicket::class)->render($venta->fresh());
        $dteLineas = explode("\n", $dteTexto);
        $this->assertStringContainsString('INVERSIONES TICAS S. A. DE C. V.', $dteLineas[0]);
    }

    public function test_cajero_puede_quitar_reducir_y_agregar_productos_enviados_a_comanda_pero_se_bloquea_al_pasar_a_cobro(): void
    {
        Queue::fake();

        $mesa = Mesa::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'numero' => '1',
            'capacidad' => 4,
            'estado' => 'LIBRE',
            'activa' => true,
        ]);

        $pedidoService = app(PedidoService::class);
        $pedido = $pedidoService->startOrder(TipoPedido::MESA, $this->cashier, $mesa->getKey());
        $detalle = $pedidoService->addProduct($pedido, $this->pupusa, $this->cashier);
        $pedidoService->updatePendingQuantity($pedido, $detalle->fresh(), 2); // cantidad = 2
        $pedidoService->sendPendingBatch($pedido->fresh(), $this->cashier);

        // Motivo obligatorio al modificar línea enviada
        try {
            $pedidoService->adjustSentLine($detalle->fresh(), 1, $this->cashier, 'no');
            $this->fail('Debió exigir un motivo de al menos 3 caracteres.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('motivo', $e->errors());
        }

        // Reducir en 1 unidad genera aviso de anulación a cocina y deja cantidad = 1
        $pedidoService->adjustSentLine($detalle->fresh(), 1, $this->cashier, 'Cliente cambió de opinión');
        $this->assertSame(1, $detalle->fresh()->cantidad);
        $this->assertSame(EstadoLineaPedido::ACTIVA, $detalle->fresh()->estado_linea);

        $avisoCocina = TrabajoImpresion::query()
            ->where('pedido_id', $pedido->getKey())
            ->where('tipo_trabajo', TipoTrabajoImpresion::COMANDA->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringContainsString('ANULACION EN COCINA', $avisoCocina->contenido);
        $this->assertStringContainsString('Cliente cambió de opinión', $avisoCocina->contenido);
        $this->assertStringContainsString('CANCELAR: -1 x Pupusa revuelta', $avisoCocina->contenido);

        // Mientras siga ABIERTO todavía puede agregar otro producto nuevo
        $nuevoDetalle = $pedidoService->addProduct($pedido->fresh(), $this->bebida, $this->cashier);
        $this->assertSame(1, $nuevoDetalle->cantidad);

        // También puede quitar completamente la línea restante enviada a cocina
        $pedidoService->adjustSentLine($detalle->fresh(), 1, $this->cashier, 'Ya no desea pupusas');
        $this->assertSame(EstadoLineaPedido::CANCELADA, $detalle->fresh()->estado_linea);

        // Enviamos la bebida a cocina y pasamos el pedido a PENDIENTE_COBRO
        $pedidoService->sendPendingBatch($pedido->fresh(), $this->cashier);
        $pedidoService->sendToCashRegister($pedido->fresh(), $this->cashier);
        $this->assertSame(EstadoComercialPedido::PENDIENTE_COBRO, $pedido->fresh()->estado_comercial);

        // Una vez en cobro, NO puede agregar ni editar/quitar productos
        try {
            $pedidoService->addProduct($pedido->fresh(), $this->pupusa, $this->cashier);
            $this->fail('No debe permitir agregar productos en PENDIENTE_COBRO.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pedido', $e->errors());
        }

        try {
            $pedidoService->adjustSentLine($nuevoDetalle->fresh(), 1, $this->cashier, 'Intento en cobro');
            $this->fail('No debe permitir modificar productos en PENDIENTE_COBRO.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pedido', $e->errors());
        }
    }

    public function test_descuento_de_pedido_se_aplica_en_totales_ticket_y_prorrateo_dte(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $pedido = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $d1 = $pedidoService->addProduct($pedido, $this->pupusa, $this->cashier); // $5.00
        $pedidoService->updatePendingQuantity($pedido, $d1->fresh(), 2); // $10.00
        $pedidoService->addProduct($pedido, $this->bebida, $this->cashier); // $2.50 -> subtotal $12.50

        // Aplicar 20% desde ChargeOrder con motivo obligatorio
        Livewire::test(ChargeOrder::class, ['pedido' => $pedido->fresh()])
            ->call('abrirModalDescuento')
            ->call('elegirPorcentajeRapido', '20')
            ->set('descuentoMotivo', 'Autorizado por el jefe - familia')
            ->call('aplicarDescuento')
            ->assertSet('descuentoModalOpen', false)
            ->assertSee('$12.50')
            ->assertSee('-$2.50')
            ->assertSee('$10.00')
            ->set('montoRecibido', '10.00')
            ->call('charge')
            ->assertHasNoErrors();

        $pedido = $pedido->fresh();
        $this->assertSame('PORCENTAJE', $pedido->descuento_tipo);
        $this->assertEquals(2.50, $pedido->descuentoMonto());
        $this->assertEquals(10.00, $pedido->total());

        // Verificar ticket incluye subtotal, descuento y total neto
        $pago = $pedido->pago()->firstOrFail();
        $ticket = app(RenderCustomerTicket::class)->render($pedido, $pago, $this->cashier);
        $this->assertStringContainsString('SUBTOTAL', $ticket);
        $this->assertStringContainsString('$12.50', $ticket);
        $this->assertStringContainsString('DESCUENTO (20%)', $ticket);
        $this->assertStringContainsString('-$2.50', $ticket);
        $this->assertStringContainsString('$10.00', $ticket);

        // Verificar que ColaVentaFiscal prorratea el descuento al centavo exacto en items[].descuento
        $cola = ColaVentaFiscal::query()->latest('id')->firstOrFail();
        $items = $cola->payload_envio['items'] ?? [];
        $sumaDescuentos = round(array_sum(array_map(fn (array $item): float => (float) ($item['descuento'] ?? 0), $items)), 2);
        $sumaBruta = round(array_sum(array_map(fn (array $item): float => (float) $item['cantidad'] * (float) $item['precio_unitario'], $items)), 2);

        $this->assertEquals(12.50, $sumaBruta);
        $this->assertEquals(2.50, $sumaDescuentos);
        $this->assertEquals(10.00, round($sumaBruta - $sumaDescuentos, 2));
    }

    public function test_gastos_al_cierre_de_caja_y_comprobantes_pdf_y_termico_en_informe_de_ventas(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $cobroService = app(CobroService::class);

        // Venta 1: Efectivo $10.00 con $2.00 de descuento -> neto $8.00
        $p1 = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $d1 = $pedidoService->addProduct($p1, $this->pupusa, $this->cashier);
        $pedidoService->updatePendingQuantity($p1, $d1->fresh(), 2); // $10.00
        $pedidoService->applyDiscount($p1->fresh(), 'MONTO', 2.00, 'Cortesía gerente', $this->cashier);
        $cobroService->charge($p1->fresh(), MetodoPago::EFECTIVO, '10.00', $this->cashier);

        // Venta 2: Tarjeta $5.00 sin descuento -> neto $5.00
        $p2 = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $pedidoService->addProduct($p2, $this->pupusa, $this->cashier);
        $cobroService->charge($p2->fresh(), MetodoPago::TARJETA, '5.00', $this->cashier, ['aprobada' => true, 'referencia' => 'POS-TEST-01']);

        // Cerrar caja con 2 gastos ($3.00 hielo + $1.50 servilletas = $4.50)
        // Esperado = $50.00 inicial + $8.00 efectivo - $4.50 gastos = $53.50
        Livewire::test(CloseSession::class)
            ->set('nuevoGastoConcepto', 'Compra de hielo')
            ->set('nuevoGastoMonto', '3.00')
            ->call('agregarGasto')
            ->set('nuevoGastoConcepto', 'Servilletas y bolsas')
            ->set('nuevoGastoMonto', '1.50')
            ->call('agregarGasto')
            ->set('efectivoContado', '53.50')
            ->set('gavetaCerrada', true)
            ->assertSee('$53.50')
            ->call('closeSession')
            ->assertHasNoErrors();

        $sesionCerrada = $this->sesion->fresh();
        $this->assertNotNull($sesionCerrada->fecha_cierre);
        $this->assertEquals(4.50, (float) $sesionCerrada->total_gastos);
        $this->assertEquals(53.50, (float) $sesionCerrada->efectivo_esperado);
        $this->assertEquals(0.00, (float) $sesionCerrada->diferencia);
        $this->assertSame(2, GastoCaja::query()->where('sesion_caja_id', $sesionCerrada->getKey())->count());

        // Verificar resumen financiero del mes como administrador
        $this->actingAs($this->admin);
        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());

        $financiero = app(ReportesService::class)->resumenFinanciero(
            now()->startOfMonth(),
            now()->endOfDay(),
            $this->establishment->getKey(),
        );

        $this->assertEquals(15.00, $financiero['ventas_brutas']);
        $this->assertEquals(2.00, $financiero['total_descuentos']);
        $this->assertEquals(13.00, $financiero['ventas_netas']);
        $this->assertEquals(8.00, $financiero['ventas_efectivo']);
        $this->assertEquals(5.00, $financiero['ventas_tarjeta']);
        $this->assertEquals(50.00, $financiero['total_fondo_inicial']);
        $this->assertEquals(4.50, $financiero['total_gastos']);
        $this->assertEquals(53.50, $financiero['efectivo_mas_caja']);
        $this->assertCount(2, $financiero['gastos']);

        // Probar descarga del comprobante PDF formal
        $pdfResponse = $this->get(route('informes.ventas.comprobante-pdf', [
            'fecha_inicio' => now()->startOfMonth()->format('Y-m-d'),
            'fecha_fin' => now()->format('Y-m-d'),
            'establecimiento_id' => $this->establishment->getKey(),
        ]));

        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());

        // Probar impresión de ticket térmico 80mm desde VentasReport
        Livewire::test(VentasReport::class)
            ->call('aplicarPeriodo', 'mes')
            ->call('imprimirComprobanteTermico');

        $trabajoReporte = TrabajoImpresion::query()
            ->where('tipo_trabajo', TipoTrabajoImpresion::CORTE_CAJA->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringContainsString('INVERSIONES TICAS S. A. DE C. V.', $trabajoReporte->contenido);
        $this->assertStringContainsString('COMPROBANTE DE INFORME DE VENTAS', $trabajoReporte->contenido);
        $this->assertStringContainsString('Compra de hielo', $trabajoReporte->contenido);
        $this->assertStringContainsString('$53.50', $trabajoReporte->contenido);
    }

    public function test_cierre_caja_service_rechaza_gasto_sin_concepto_o_monto_invalido(): void
    {
        $this->expectException(ValidationException::class);

        app(CierreCajaService::class)->cerrar(
            $this->sesion,
            '50.00',
            $this->cashier,
            [['concepto' => '', 'monto' => '5.00']],
        );
    }
}
