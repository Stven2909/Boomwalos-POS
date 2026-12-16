<?php

namespace Tests\Feature\Pos;

use App\Application\Printing\RenderCorteCaja;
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
use App\Filament\Pages\Pos\OrderEntry;
use App\Filament\Pages\Pos\ServiceSelection;
use App\Models\Categoria;
use App\Models\ColaVentaFiscal;
use App\Models\ConfiguracionFiscal;
use App\Models\Establecimiento;
use App\Models\EventoAuditoria;
use App\Models\GastoCaja;
use App\Models\Impresora;
use App\Models\Mesa;
use App\Models\Pago;
use App\Models\PortalSnapshotOutbox;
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
use Illuminate\Auth\Access\AuthorizationException;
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

    public function test_eliminar_producto_comandado_exige_administrador_o_pin_y_se_bloquea_al_pasar_a_cobro(): void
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

        // Cajero SIN autorización de administrador es rechazado
        try {
            $pedidoService->adjustSentLine($detalle->fresh(), 1, $this->cashier, 'Cliente cambió de opinión');
            $this->fail('Cajero sin administrador no debe poder quitar producto comandado.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('administrador', strtolower($e->getMessage()));
        }

        // Cajero desde OrderEntry CON PIN válido de administrador reduce 1 unidad
        Livewire::test(OrderEntry::class, ['pedido' => $pedido->fresh()])
            ->call('openSentLineCancelModal', $detalle->getKey(), 1)
            ->set('sentLineReason', 'Cliente cambió de opinión')
            ->set('sentLineAdminUser', 'admin01')
            ->set('sentLineAdminPin', '1234')
            ->call('confirmSentLineAdjustment')
            ->assertSet('sentLineModalOpen', false);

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

        // Verificar que auditoría registró al administrador que autorizó
        $auditoria = EventoAuditoria::query()
            ->where('tipo_evento', 'detalle_pedido_reducido')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($this->admin->getKey(), $auditoria->payload['autorizado_por_id']);

        // Mientras siga ABIERTO todavía puede agregar otro producto nuevo
        $nuevoDetalle = $pedidoService->addProduct($pedido->fresh(), $this->bebida, $this->cashier);
        $this->assertSame(1, $nuevoDetalle->cantidad);

        // Administrador directo puede quitar completamente la línea restante enviada a cocina
        $pedidoService->adjustSentLine($detalle->fresh(), 1, $this->admin, 'Ya no desea pupusas');
        $this->assertSame(EstadoLineaPedido::CANCELADA, $detalle->fresh()->estado_linea);

        // Enviamos la bebida a cocina y pasamos el pedido a PENDIENTE_COBRO
        $pedidoService->sendPendingBatch($pedido->fresh(), $this->cashier);
        $pedidoService->sendToCashRegister($pedido->fresh(), $this->cashier);
        $this->assertSame(EstadoComercialPedido::PENDIENTE_COBRO, $pedido->fresh()->estado_comercial);

        // Una vez en cobro, NO puede agregar ni editar/quitar productos (ni siquiera admin)
        try {
            $pedidoService->addProduct($pedido->fresh(), $this->pupusa, $this->admin);
            $this->fail('No debe permitir agregar productos en PENDIENTE_COBRO.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pedido', $e->errors());
        }

        try {
            $pedidoService->adjustSentLine($nuevoDetalle->fresh(), 1, $this->admin, 'Intento en cobro');
            $this->fail('No debe permitir modificar productos en PENDIENTE_COBRO.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('pedido', $e->errors());
        }
    }

    public function test_cambio_de_precio_puntual_solo_administrador_o_pin_sin_alterar_catalogo(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $pedido = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $detalle = $pedidoService->addProduct($pedido, $this->pupusa, $this->cashier); // $5.00

        // Cajero sin autorización es rechazado
        try {
            $pedidoService->overrideLinePrice($detalle->fresh(), 4.25, $this->cashier, 'Porción pequeña');
            $this->fail('Cajero sin administrador no debe poder cambiar precios.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('administrador', strtolower($e->getMessage()));
        }

        // Cajero desde OrderEntry CON PIN de administrador cambia el precio a $4.25
        Livewire::test(OrderEntry::class, ['pedido' => $pedido->fresh()])
            ->call('openPriceModal', $detalle->getKey())
            ->set('priceNewValue', '4.25')
            ->set('priceReason', 'Porción especial autorizada')
            ->set('priceAdminUser', 'admin01')
            ->set('priceAdminPin', '1234')
            ->call('confirmPriceOverride')
            ->assertSet('priceModalOpen', false);

        $this->assertEquals(4.25, (float) $detalle->fresh()->precio_unitario);
        $this->assertEquals(4.25, $pedido->fresh()->total());
        // El precio base del catálogo permanece intacto en $5.00
        $this->assertEquals(5.00, (float) $this->pupusa->fresh()->precio);

        $auditoria = EventoAuditoria::query()
            ->where('tipo_evento', 'detalle_precio_modificado')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame($this->admin->getKey(), $auditoria->payload['autorizado_por_id']);
        $this->assertEquals(5.00, $auditoria->payload['precio_anterior']);
        $this->assertEquals(4.25, $auditoria->payload['precio_nuevo']);
    }

    public function test_descuento_general_exige_administrador_o_pin_y_prorratea_dte(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $pedido = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $d1 = $pedidoService->addProduct($pedido, $this->pupusa, $this->cashier); // $5.00
        $pedidoService->updatePendingQuantity($pedido, $d1->fresh(), 2); // $10.00
        $pedidoService->addProduct($pedido, $this->bebida, $this->cashier); // $2.50 -> subtotal $12.50

        // Cajero sin autorización de administrador es rechazado
        try {
            $pedidoService->applyDiscount($pedido->fresh(), 'PORCENTAJE', 20, 'Autorizado por jefe', $this->cashier);
            $this->fail('Cajero sin administrador no debe poder aplicar descuento.');
        } catch (AuthorizationException $e) {
            $this->assertStringContainsString('administrador', strtolower($e->getMessage()));
        }

        // Descuento del 100% (total $0.00) es rechazado para proteger la emisión DTE
        try {
            $pedidoService->applyDiscount($pedido->fresh(), 'PORCENTAJE', 100, 'Cortesía total', $this->admin);
            $this->fail('No debe permitir descuento del 100% que deje total en $0.00.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('descuento_valor', $e->errors());
        }

        // Cajero en ChargeOrder aplicando 20% con PIN de administrador
        Livewire::test(ChargeOrder::class, ['pedido' => $pedido->fresh()])
            ->call('abrirModalDescuento')
            ->call('elegirPorcentajeRapido', '20')
            ->set('descuentoMotivo', 'Autorizado por el jefe - familia')
            ->set('descuentoAdminUser', 'admin01')
            ->set('descuentoAdminPin', 'wrong')
            ->call('aplicarDescuento')
            ->assertSet('descuentoModalOpen', true)
            ->set('descuentoAdminPin', '1234')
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
        $this->assertSame($this->admin->getKey(), $pedido->descuento_aplicado_por_id);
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

    public function test_pre_cuenta_imprime_detalle_sin_cobrar_ni_emitir_dte(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $pedido = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $pedidoService->addProduct($pedido, $this->pupusa, $this->cashier);
        $pedidoService->addProduct($pedido, $this->bebida, $this->cashier);

        Livewire::test(OrderEntry::class, ['pedido' => $pedido->fresh()])
            ->call('printPreCuenta')
            ->assertHasNoErrors();

        $trabajo = TrabajoImpresion::query()
            ->where('pedido_id', $pedido->getKey())
            ->where('tipo_trabajo', TipoTrabajoImpresion::PRE_CUENTA->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringContainsString('INVERSIONES TICAS S. A. DE C. V.', $trabajo->contenido);
        $this->assertStringContainsString('*** PRE-CUENTA ***', $trabajo->contenido);
        $this->assertStringContainsString('DOCUMENTO NO FISCAL', $trabajo->contenido);
        $this->assertStringContainsString('NO ES COMPROBANTE DE PAGO', $trabajo->contenido);
        $this->assertStringContainsString('Pupusa revuelta', $trabajo->contenido);
        $this->assertStringContainsString('TOTAL A PAGAR:', $trabajo->contenido);
        $this->assertStringContainsString('$7.50', $trabajo->contenido);

        // Verifica que NO se cobró ni se generó DTE
        $this->assertSame(EstadoComercialPedido::ABIERTO, $pedido->fresh()->estado_comercial);
        $this->assertSame(0, Pago::query()->where('pedido_id', $pedido->getKey())->count());
        $this->assertSame(0, VentaFiscalPos::query()->where('pedido_id', $pedido->getKey())->count());
    }

    public function test_gastos_en_turno_y_al_cierre_mas_pdf_diario_y_termico(): void
    {
        Queue::fake();

        $pedidoService = app(PedidoService::class);
        $cobroService = app(CobroService::class);

        // Venta 1: Efectivo $10.00 con $2.00 de descuento autorizado por admin -> neto $8.00
        $p1 = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $d1 = $pedidoService->addProduct($p1, $this->pupusa, $this->cashier);
        $pedidoService->updatePendingQuantity($p1, $d1->fresh(), 2); // $10.00
        $pedidoService->applyDiscount($p1->fresh(), 'MONTO', 2.00, 'Cortesía gerente', $this->cashier, $this->admin);
        $cobroService->charge($p1->fresh(), MetodoPago::EFECTIVO, '10.00', $this->cashier);

        // Venta 2: Tarjeta $5.00 sin descuento -> neto $5.00
        $p2 = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $pedidoService->addProduct($p2, $this->pupusa, $this->cashier);
        $cobroService->charge($p2->fresh(), MetodoPago::TARJETA, '5.00', $this->cashier, ['aprobada' => true, 'referencia' => 'POS-TEST-01']);

        // Gasto 1 reportado DURANTE EL TURNO desde ServiceSelection ($3.00 hielo)
        Livewire::test(ServiceSelection::class)
            ->call('openExpenseModal')
            ->set('gastoConcepto', 'Compra de hielo')
            ->set('gastoMonto', '3.00')
            ->call('saveShiftExpense')
            ->assertSet('expenseModalOpen', false);

        // Cajero puede descargar el PDF exacto de su sesión de caja (por sesion_caja_id) antes de cerrar
        $pdfTurnoCajero = $this->get(route('informes.ventas.comprobante-pdf', [
            'sesion_caja_id' => $this->sesion->getKey(),
        ]));
        $pdfTurnoCajero->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdfTurnoCajero->getContent());

        // Cajero también puede descargar el PDF diario de hoy (1 solo día)
        $hoy = now()->format('Y-m-d');
        $pdfDiarioCajero = $this->get(route('informes.ventas.comprobante-pdf', [
            'fecha_inicio' => $hoy,
            'fecha_fin' => $hoy,
            'establecimiento_id' => $this->establishment->getKey(),
        ]));
        $pdfDiarioCajero->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdfDiarioCajero->getContent());

        // Cajero NO puede descargar un rango de varios días (exclusivo de ver_reportes)
        $this->get(route('informes.ventas.comprobante-pdf', [
            'fecha_inicio' => now()->subDays(5)->format('Y-m-d'),
            'fecha_fin' => $hoy,
            'establecimiento_id' => $this->establishment->getKey(),
        ]))->assertForbidden();

        // Gasto 2 reportado AL CIERRE ($1.50 servilletas) -> total gastos = $4.50
        // Esperado = $50.00 inicial + $8.00 efectivo - $4.50 gastos = $53.50
        Livewire::test(CloseSession::class)
            ->assertSee('Compra de hielo')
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

        // Verificar que RenderCorteCaja incluye razón social, total de gastos y detalle de gastos
        $corteTicket = app(RenderCorteCaja::class)->render($sesionCerrada, $this->cashier);
        $this->assertStringContainsString('INVERSIONES TICAS S. A. DE C. V.', $corteTicket);
        $this->assertStringContainsString('Gastos caja       -$4.50', $corteTicket);
        $this->assertStringContainsString('Compra de hielo', $corteTicket);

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

        // Probar descarga del comprobante PDF formal multi-día como administrador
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

    public function test_propina_10_porciento_automatica_en_mesa_opcional_en_mostrador_quitable_y_enviada_al_dte(): void
    {
        Queue::fake();
        config(['pos.propina_auto_mesa' => true, 'pos.propina_porcentaje_default' => 10.0]);

        $pedidoService = app(PedidoService::class);

        // Mostrador / Para llevar empieza sin propina por defecto
        $mostrador = $pedidoService->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $this->assertFalse($mostrador->propinaActiva());
        $this->assertEquals(0.00, $mostrador->propinaMonto());

        // Mesa (Comer aquí) activa 10% automáticamente
        $mesa = Mesa::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'numero' => '12',
            'capacidad' => 4,
            'estado' => 'LIBRE',
            'activa' => true,
        ]);

        $mesaPedido = $pedidoService->startOrder(TipoPedido::MESA, $this->cashier, $mesa->getKey());
        $d1 = $pedidoService->addProduct($mesaPedido, $this->pupusa, $this->cashier); // $5.00
        $pedidoService->updatePendingQuantity($mesaPedido, $d1->fresh(), 4); // $20.00 subtotal
        $pedidoService->applyDiscount($mesaPedido->fresh(), 'PORCENTAJE', 20, 'Cortesía gerente', $this->cashier, $this->admin); // -$4.00 => consumo neto $16.00
        $pedidoService->sendPendingBatch($mesaPedido->fresh(), $this->cashier);

        // 10% sobre consumo neto $16.00 = $1.60 => total $17.60
        $mesaPedido = $mesaPedido->fresh();
        $this->assertTrue($mesaPedido->propinaActiva());
        $this->assertEquals(16.00, $mesaPedido->consumoNeto());
        $this->assertEquals(1.60, $mesaPedido->propinaMonto());
        $this->assertEquals(17.60, $mesaPedido->total());

        // Pre-cuenta incluye propina sin el aviso de "Propina voluntaria"
        Livewire::test(OrderEntry::class, ['pedido' => $mesaPedido])
            ->call('printPreCuenta')
            ->assertHasNoErrors();

        $preCuenta = TrabajoImpresion::query()
            ->where('pedido_id', $mesaPedido->getKey())
            ->where('tipo_trabajo', TipoTrabajoImpresion::PRE_CUENTA->value)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringContainsString('PROPINA (10%):', $preCuenta->contenido);
        $this->assertStringContainsString('+$1.60', $preCuenta->contenido);
        $this->assertStringContainsString('$17.60', $preCuenta->contenido);
        $this->assertStringNotContainsString('Propina voluntaria', $preCuenta->contenido);

        // Pasar a caja: cajero puede quitarla con 1 toque (sin PIN) y volverla a activar
        $pedidoService->sendToCashRegister($mesaPedido->fresh(), $this->cashier);

        Livewire::test(ChargeOrder::class, ['pedido' => $mesaPedido->fresh()])
            ->assertSee('$17.60')
            ->call('togglePropina') // quitar propina => $16.00
            ->assertSee('$16.00')
            ->call('togglePropina') // volver a activar 10% => $17.60
            ->assertSee('$17.60')
            ->set('montoRecibido', '20.00')
            ->call('charge')
            ->assertHasNoErrors();

        $mesaPedido = $mesaPedido->fresh();
        $this->assertEquals(1.60, (float) $mesaPedido->propina_monto);

        // Ticket final incluye PROPINA (10%) +$1.60 y TOTAL $17.60
        $pago = $mesaPedido->pago()->firstOrFail();
        $ticket = app(RenderCustomerTicket::class)->render($mesaPedido, $pago, $this->cashier);
        $this->assertStringContainsString('PROPINA (10%)  +$1.60', $ticket);
        $this->assertStringContainsString('TOTAL  $17.60', $ticket);

        // Outbox fiscal envía propina = 1.60 al DTE (no gravada) y descuentos prorrateados sobre $20 -> $16
        $cola = ColaVentaFiscal::query()->latest('id')->firstOrFail();
        $this->assertEquals(1.60, (float) ($cola->payload_envio['propina'] ?? 0));

        // Reportes separan ventas netas ($16.00), propinas ($1.60) y total cobrado ($17.60)
        $this->actingAs($this->admin);
        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());

        $financiero = app(ReportesService::class)->resumenFinanciero(
            now()->startOfDay(),
            now()->endOfDay(),
            $this->establishment->getKey(),
        );
        $this->assertEquals(16.00, $financiero['ventas_netas']);
        $this->assertEquals(1.60, $financiero['total_propinas']);
        $this->assertEquals(17.60, $financiero['total_cobrado']);
        $this->assertEquals(17.60, $financiero['ventas_efectivo']);
        // Art. 49 Ley IVA: ticket_promedio mide ventas netas sin propina.
        $this->assertEquals(16.00, $financiero['ticket_promedio']);

        // Snapshot del portal también incluye subtotal, descuento y propina
        $outboxPortal = PortalSnapshotOutbox::query()->latest('id')->first();
        if ($outboxPortal !== null) {
            $this->assertEquals('20.00', $outboxPortal->payload['subtotal']);
            $this->assertEquals('4.00', $outboxPortal->payload['descuento']);
            $this->assertEquals('1.60', $outboxPortal->payload['propina']);
            $this->assertEquals('17.60', $outboxPortal->payload['total']);
        }

        // Corte de caja incluye línea informativa de propinas
        $sesionCerrada = app(CierreCajaService::class)->cerrar($this->sesion, '67.60', $this->admin);
        $corteTicket = app(RenderCorteCaja::class)->render($sesionCerrada, $this->admin);
        $this->assertStringContainsString('(Incl. propinas) $1.60', $corteTicket);
    }
}
