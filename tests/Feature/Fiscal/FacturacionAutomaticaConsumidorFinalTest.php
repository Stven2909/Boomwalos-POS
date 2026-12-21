<?php

namespace Tests\Feature\Fiscal;

use App\Application\Fiscal\FiscalOutboxService;
use App\Enums\EstadoMesa;
use App\Enums\EstadoVentaFiscal;
use App\Enums\MetodoPago;
use App\Enums\TipoPedido;
use App\Jobs\EnviarVentasFiscalesJob;
use App\Models\Categoria;
use App\Models\ConfiguracionFiscal;
use App\Models\ContribuyenteFrecuente;
use App\Models\Establecimiento;
use App\Models\Impresora;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PortalSnapshotOutbox;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\TrabajoImpresion;
use App\Models\User;
use App\Models\VentaFiscalPos;
use App\Services\CobroService;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FacturacionAutomaticaConsumidorFinalTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Establecimiento $establishment;

    private Mesa $table;

    private Producto $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->cashier = User::factory()->create([
            'usuario' => '41',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Los Boomwalos Restaurante',
            'direccion' => 'Los Planes de Renderos',
        ]);

        $this->table = Mesa::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'numero' => '5',
            'zona' => 'SALON',
            'estado' => EstadoMesa::LIBRE,
        ]);

        $category = Categoria::create(['nombre' => 'Pupusas']);
        $this->product = Producto::create([
            'categoria_id' => $category->getKey(),
            'nombre' => 'Pupusa revuelta',
            'precio' => 2.50,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => 0,
            'fecha_apertura' => now(),
        ]);

        Impresora::create([
            'nombre' => 'Ticket',
            'tipo' => 'TICKET',
            'activa' => true,
            'configuracion' => ['driver' => 'queue'],
        ]);

        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'codigo_establecimiento' => 'M001',
            'codigo_punto_venta' => 'P001',
            'fiscal_habilitada' => true,
            'cliente_key' => 'est-test',
            'cliente_secret' => 'secret-test',
            'intentos_maximos' => 3,
        ]);

        // Evita bloqueos reales de socket durante pruebas.
        config(['fiscal.url' => 'http://127.0.0.1:1', 'fiscal.probe_timeout' => 1]);
    }

    private function nuevoPedido(?Producto $producto = null): Pedido
    {
        $service = app(PedidoService::class);
        $pedido = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $service->addProduct($pedido, $producto ?? $this->product, $this->cashier);

        return $pedido->fresh();
    }

    public function test_efectivo_y_tarjeta_generan_venta_fiscal_tipo_01_y_dte_esperado_true(): void
    {
        Queue::fake();

        $pedidoEfectivo = $this->nuevoPedido();
        $pagoEfectivo = app(CobroService::class)->charge(
            $pedidoEfectivo,
            MetodoPago::EFECTIVO,
            '5.00',
            $this->cashier,
        );

        $ventaEfectivo = VentaFiscalPos::where('pago_id', $pagoEfectivo->getKey())->firstOrFail();
        $this->assertSame('01', $ventaEfectivo->cola->payload_envio['tipoDte']);
        $this->assertSame('01', $ventaEfectivo->cola->payload_envio['metodoPago']);
        $this->assertSame('EFECTIVO', $ventaEfectivo->metodo_pago);
        $this->assertNotNull($ventaEfectivo->fecha_emision);
        $this->assertNull($ventaEfectivo->receptor);

        $snapshotEfectivo = PortalSnapshotOutbox::where('pedido_id', $pedidoEfectivo->getKey())->firstOrFail();
        $this->assertTrue($snapshotEfectivo->payload['dte_esperado']);

        $pedidoTarjeta = $this->nuevoPedido();
        $pagoTarjeta = app(CobroService::class)->charge(
            $pedidoTarjeta,
            MetodoPago::TARJETA,
            null,
            $this->cashier,
            ['aprobada' => true],
        );

        $ventaTarjeta = VentaFiscalPos::where('pago_id', $pagoTarjeta->getKey())->firstOrFail();
        $this->assertSame('01', $ventaTarjeta->cola->payload_envio['tipoDte']);
        $this->assertSame('02', $ventaTarjeta->cola->payload_envio['metodoPago']);
        $this->assertSame('TARJETA', $ventaTarjeta->metodo_pago);

        $snapshotTarjeta = PortalSnapshotOutbox::where('pedido_id', $pedidoTarjeta->getKey())->firstOrFail();
        $this->assertTrue($snapshotTarjeta->payload['dte_esperado']);

        Queue::assertPushed(EnviarVentasFiscalesJob::class, 2);
    }

    public function test_cobro_con_correo_valido_persiste_en_pedido_y_mantiene_limpieza_de_receptor_al_sincronizar(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();
        $pago = app(CobroService::class)->charge(
            $pedido,
            MetodoPago::EFECTIVO,
            '5.00',
            $this->cashier,
            null,
            ['correo_cliente' => '  Cliente.Test@Example.COM  '],
        );

        $pedido->refresh();
        $this->assertSame('cliente.test@example.com', $pedido->correo_cliente);

        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();
        $this->assertSame('cliente.test@example.com', $venta->cola->payload_envio['cliente']['correo']);

        Http::fake(['*' => Http::response(['codigoGeneracion' => '11111111-2222-3333-4444-555555555555', 'estado' => 'RECIBIDA'], 202)]);

        (new EnviarVentasFiscalesJob($venta->getKey()))->handle(app(FiscalOutboxService::class));

        $venta->refresh();
        $this->assertSame(EstadoVentaFiscal::SINCRONIZADO->value, $venta->estado->value);
        $this->assertNull($venta->receptor);
        $this->assertSame('cliente.test@example.com', $pedido->fresh()->correo_cliente);
    }

    public function test_correo_invalido_o_fuera_de_rango_6_100_bloquea_cobro_y_set_customer_email(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();
        $pedidoService = app(PedidoService::class);

        // setCustomerEmail acepta null / vacío y rechaza formatos inválidos o fuera de 6–100.
        $pedidoService->setCustomerEmail($pedido, '   ', $this->cashier);
        $this->assertNull($pedido->fresh()->correo_cliente);

        try {
            $pedidoService->setCustomerEmail($pedido, 'a@b.c', $this->cashier); // 5 chars (< 6)
            $this->fail('Debió rechazar correo menor a 6 caracteres.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('correo_cliente', $e->errors());
        }

        $largo = str_repeat('a', 92).'@test.com'; // 101 chars (> 100)
        try {
            app(CobroService::class)->charge(
                $pedido,
                MetodoPago::EFECTIVO,
                '5.00',
                $this->cashier,
                null,
                ['correo_cliente' => $largo],
            );
            $this->fail('Debió bloquear correo mayor a 100 caracteres.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('correo_cliente', $e->errors());
        }

        try {
            app(CobroService::class)->charge(
                $pedido,
                MetodoPago::EFECTIVO,
                '5.00',
                $this->cashier,
                null,
                ['correo_cliente' => 'juan@gmail,com'],
            );
            $this->fail('Debió bloquear correo mal formado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('correo_cliente', $e->errors());
        }

        $this->assertDatabaseCount('pagos', 0);
        $this->assertDatabaseCount('ventas_fiscales_pos', 0);
    }

    public function test_art119_bloquea_venta_mayor_a_25000_sin_identificacion_y_permite_con_datos(): void
    {
        Queue::fake();

        $caro = Producto::create([
            'categoria_id' => $this->product->categoria_id,
            'nombre' => 'Banquete Corporativo',
            'precio' => 25000.01,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        $pedido = $this->nuevoPedido($caro);

        try {
            app(CobroService::class)->charge($pedido, MetodoPago::EFECTIVO, '25001.00', $this->cashier);
            $this->fail('Debió bloquear venta > $25,000 sin identificación (Art. 119 CT).');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('identificacion', $e->errors());
        }

        $this->assertDatabaseCount('pagos', 0);

        $pago = app(CobroService::class)->charge(
            $pedido,
            MetodoPago::EFECTIVO,
            '25001.00',
            $this->cashier,
            null,
            [
                'tipo_dte' => '01',
                'receptor' => [
                    'nombre' => 'Juan Pérez',
                    'dui' => '01234567-8',
                ],
            ],
        );

        $this->assertNotNull($pago);
        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();
        $this->assertSame('Juan Pérez', $venta->cola->payload_envio['cliente']['nombre']);
    }

    public function test_umbral_identificacion_default_0_no_bloquea_1095_pero_bloquea_si_se_activa(): void
    {
        Queue::fake();

        $evento = Producto::create([
            'categoria_id' => $this->product->categoria_id,
            'nombre' => 'Evento familiar',
            'precio' => 1100.00,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        // Default 0: no bloquea ventas de $1,100 sin DUI/NIT (Aviso DGII 05/09/2024).
        $this->assertSame(0.0, (float) config('fiscal.umbral_identificacion'));
        $pedidoLibre = $this->nuevoPedido($evento);
        $pagoLibre = app(CobroService::class)->charge($pedidoLibre, MetodoPago::EFECTIVO, '1100.00', $this->cashier);
        $this->assertNotNull($pagoLibre);

        // Si se activa explícitamente el umbral en config, sí bloquea.
        config(['fiscal.umbral_identificacion' => 1095.00]);
        $pedidoBloqueado = $this->nuevoPedido($evento);

        try {
            app(CobroService::class)->charge($pedidoBloqueado, MetodoPago::EFECTIVO, '1100.00', $this->cashier);
            $this->fail('Debió bloquear cuando umbral_identificacion está activo.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('identificacion', $e->errors());
        }
    }

    public function test_ccf_con_contribuyente_frecuente_emite_03_con_distrito_y_rechaza_ccf_incompleto(): void
    {
        Queue::fake();

        $contribuyente = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-111-0',
            'nrc' => '123456-7',
            'nombre' => 'Empresa Cliente S.A. de C.V.',
            'nombre_comercial' => 'Empresa Cliente',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Programación Informática',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'telefono' => '22223333',
            'correo' => 'facturas@cliente.example',
        ]);

        $resultados = ContribuyenteFrecuente::buscar($this->establishment->getKey(), '123456-7');
        $this->assertCount(1, $resultados);
        $this->assertSame($contribuyente->id, $resultados->first()->id);

        // CCF sin distrito debe bloquearse.
        $pedidoIncompleto = $this->nuevoPedido();
        $receptorSinDistrito = $contribuyente->toReceptorArray();
        $receptorSinDistrito['distrito'] = '';

        try {
            app(CobroService::class)->charge(
                $pedidoIncompleto,
                MetodoPago::EFECTIVO,
                '5.00',
                $this->cashier,
                null,
                ['tipo_dte' => '03', 'receptor' => $receptorSinDistrito],
            );
            $this->fail('Debió bloquear CCF sin distrito explícito.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ccf', $e->errors());
        }

        // CCF completo emite DTE-03 con distrito.
        $pedidoCcf = $this->nuevoPedido();
        $pago = app(CobroService::class)->charge(
            $pedidoCcf,
            MetodoPago::EFECTIVO,
            '5.00',
            $this->cashier,
            null,
            ['tipo_dte' => '03', 'receptor' => $contribuyente->toReceptorArray()],
        );

        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();
        $this->assertSame('03', $venta->cola->payload_envio['tipoDte']);
        $this->assertSame('14', $venta->cola->payload_envio['cliente']['distrito']);
        $this->assertSame('06141203181110', $venta->cola->payload_envio['cliente']['nit']);
        $this->assertSame('1234567', $venta->cola->payload_envio['cliente']['nrc']);
    }

    public function test_reconciliar_no_reimprime_dte_si_venta_no_fue_en_contingencia(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();
        $pago = app(CobroService::class)->charge($pedido, MetodoPago::EFECTIVO, '5.00', $this->cashier);
        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();

        // Simulamos venta normal (NO contingencia) que tuvo código de generación pero retraso de cola.
        $venta->update([
            'codigo_generacion' => 'AAAAAAAA-BBBB-CCCC-DDDD-EEEEEEEEEEEE',
            'estado' => EstadoVentaFiscal::NO->value,
        ]);
        $venta->cola()->update(['contingencia' => false]);

        $trabajosAntes = TrabajoImpresion::where('pedido_id', $pedido->getKey())->count();

        Http::fake(['*' => Http::response([
            'codigoGeneracion' => $venta->codigo_generacion,
            'numeroControl' => 'DTE-01-M001P001-000000000000050',
            'estadoFiscal' => 'SEALED',
            'selloRecepcion' => 'SELLO-NORMAL-50',
        ], 200)]);

        $selladas = app(FiscalOutboxService::class)->reconciliar();

        $this->assertSame(1, $selladas);
        $this->assertSame(EstadoVentaFiscal::SINCRONIZADO->value, $venta->fresh()->estado->value);
        // No creó ningún trabajo extra de reimpresión porque contingencia === false.
        $this->assertSame($trabajosAntes, TrabajoImpresion::where('pedido_id', $pedido->getKey())->count());
    }

    public function test_hay_conexion_usa_cache_durante_ttl_configurado(): void
    {
        $url = 'http://127.0.0.1:1';
        config(['fiscal.url' => $url, 'fiscal.probe_cache_seconds' => 20]);

        $cacheKey = 'fiscal:probe:'.sha1($url);
        Cache::put($cacheKey, true, 20);

        // Aunque el puerto 1 esté cerrado, lee el resultado cacheado.
        $this->assertTrue(app(FiscalOutboxService::class)->hayConexion());

        Cache::forget($cacheKey);
        $this->assertFalse(app(FiscalOutboxService::class)->hayConexion());
        $this->assertFalse(Cache::get($cacheKey));
    }

    public function test_tipo_dte_01_no_se_promueve_a_03_aunque_receptor_incluya_nrc(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();
        $pago = app(CobroService::class)->charge(
            $pedido,
            MetodoPago::EFECTIVO,
            '5.00',
            $this->cashier,
            null,
            [
                'tipo_dte' => '01',
                'receptor' => [
                    'nombre' => 'Cliente Identificado',
                    'nit' => '06141203181110',
                    'nrc' => '1234567',
                ],
            ],
        );

        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();
        $this->assertSame('01', $venta->cola->payload_envio['tipoDte']);
    }

    public function test_ccf_con_contribuyente_sin_correo_usa_correo_capturado_en_caja(): void
    {
        Queue::fake();

        $contribuyente = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-220519-101-5',
            'nrc' => '234567-8',
            'nombre' => 'Distribuidora Sin Correo S.A. de C.V.',
            'cod_actividad' => '46900',
            'desc_actividad' => 'Venta al por mayor de otros productos',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
            'complemento' => 'Bulevar Los Próceres, San Salvador',
            'correo' => null,
        ]);

        $pedido = $this->nuevoPedido();
        $pago = app(CobroService::class)->charge(
            $pedido,
            MetodoPago::EFECTIVO,
            '5.00',
            $this->cashier,
            null,
            [
                'tipo_dte' => '03',
                'correo_cliente' => '  Caja@Distribuidora.Example  ',
                'receptor' => $contribuyente->toReceptorArray(),
            ],
        );

        $venta = VentaFiscalPos::where('pago_id', $pago->getKey())->firstOrFail();
        $this->assertSame('03', $venta->cola->payload_envio['tipoDte']);
        $this->assertSame('caja@distribuidora.example', $venta->cola->payload_envio['cliente']['correo']);
        $this->assertSame('caja@distribuidora.example', $pedido->fresh()->correo_cliente);
    }
}
