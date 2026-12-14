<?php

namespace Tests\Feature\Pos;

use App\Contracts\EstablishmentContextInterface;
use App\Enums\MetodoPago;
use App\Enums\TipoPedido;
use App\Filament\Pages\Pos\ChargeOrder;
use App\Filament\Pages\Pos\OrderEntry;
use App\Models\Categoria;
use App\Models\ConfiguracionFiscal;
use App\Models\ContribuyenteFrecuente;
use App\Models\Establecimiento;
use App\Models\Impresora;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\User;
use App\Models\VentaFiscalPos;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ChargeOrderFiscalUiTest extends TestCase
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
            'usuario' => '88',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Los Boomwalos Restaurante',
            'direccion' => 'Los Planes de Renderos',
        ]);

        $this->cashier->establecimientos()->attach($this->establishment->getKey());
        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());
        $this->actingAs($this->cashier);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => '25.00',
            'fecha_apertura' => now(),
        ]);

        Impresora::create([
            'nombre' => 'Ticket Caja',
            'tipo' => 'TICKET',
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
            'configuracion' => ['driver' => 'queue'],
        ]);

        ConfiguracionFiscal::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'razon_social' => 'INVERSIONES TICAS S. A. DE C. V.',
            'codigo_establecimiento' => 'M001',
            'codigo_punto_venta' => 'P001',
            'fiscal_habilitada' => true,
            'cliente_key' => 'est-ui',
            'cliente_secret' => 'secret-ui',
            'intentos_maximos' => 3,
        ]);

        $category = Categoria::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nombre' => 'Pupusas',
            'activa' => true,
        ]);

        $this->product = Producto::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'categoria_id' => $category->getKey(),
            'nombre' => 'Pupusa de queso',
            'precio' => 2.00,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        config(['fiscal.url' => 'http://127.0.0.1:1', 'fiscal.probe_timeout' => 1]);
    }

    private function nuevoPedido(?Producto $producto = null): Pedido
    {
        $service = app(PedidoService::class);
        $pedido = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
        $service->addProduct($pedido, $producto ?? $this->product, $this->cashier);

        return $pedido->fresh();
    }

    public function test_charge_order_emite_factura_01_con_correo_y_con_sin_correo(): void
    {
        Queue::fake();

        $pedidoConCorreo = $this->nuevoPedido();

        Livewire::test(ChargeOrder::class, ['pedido' => $pedidoConCorreo])
            ->assertSet('tipoDte', '01')
            ->set('correoCliente', '  Cliente@Boomwalos.Example  ')
            ->set('montoRecibido', '5.00')
            ->call('charge')
            ->assertHasNoErrors();

        $this->assertSame('cliente@boomwalos.example', $pedidoConCorreo->fresh()->correo_cliente);
        $this->assertStringContainsString('Comprobante de pago', (string) session('pos_feedback'));

        $venta1 = VentaFiscalPos::where('pedido_id', $pedidoConCorreo->getKey())->firstOrFail();
        $this->assertSame('01', $venta1->cola->payload_envio['tipoDte']);
        $this->assertSame('cliente@boomwalos.example', $venta1->cola->payload_envio['cliente']['correo']);

        // Segundo pedido: el cajero usa el botón "Sin correo" (decisión 1D).
        $pedidoSinCorreo = $this->nuevoPedido();

        Livewire::test(ChargeOrder::class, ['pedido' => $pedidoSinCorreo])
            ->set('correoCliente', 'borrame@test.com')
            ->call('limpiarCorreo')
            ->assertSet('correoCliente', '')
            ->set('montoRecibido', '5.00')
            ->call('charge');

        $this->assertNull($pedidoSinCorreo->fresh()->correo_cliente);
        $venta2 = VentaFiscalPos::where('pedido_id', $pedidoSinCorreo->getKey())->firstOrFail();
        $this->assertSame('01', $venta2->cola->payload_envio['tipoDte']);
        $this->assertNull(data_get($venta2->cola->payload_envio, 'cliente.correo'));
    }

    public function test_charge_order_bloquea_correo_invalido_6b_sin_registrar_pago(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();

        Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->set('correoCliente', 'correo-invalido')
            ->set('montoRecibido', '5.00')
            ->call('charge')
            ->assertSet('feedback', fn ($val) => is_string($val) && str_contains($val, '6 y 100'));

        $this->assertDatabaseCount('pagos', 0);
        $this->assertDatabaseCount('ventas_fiscales_pos', 0);
    }

    public function test_charge_order_emite_ccf_03_con_contribuyente_frecuente_sin_correo_y_correo_en_caja(): void
    {
        Queue::fake();

        $contribuyente = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-111-0',
            'nrc' => '123456-7',
            'nombre' => 'Empresa Frecuente S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'correo' => null,
        ]);

        $pedido = $this->nuevoPedido();

        Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->call('seleccionarTipoDte', '03')
            ->assertSet('tipoDte', '03')
            ->set('busquedaContribuyente', '123456')
            ->call('seleccionarContribuyente', $contribuyente->getKey())
            ->assertSet('selectedContribuyenteId', $contribuyente->getKey())
            ->set('correoCliente', 'contabilidad@frecuente.example')
            ->set('montoRecibido', '5.00')
            ->call('charge');

        $venta = VentaFiscalPos::where('pedido_id', $pedido->getKey())->firstOrFail();
        $this->assertSame('03', $venta->cola->payload_envio['tipoDte']);
        $this->assertSame('14', $venta->cola->payload_envio['cliente']['distrito']);
        $this->assertSame('contabilidad@frecuente.example', $venta->cola->payload_envio['cliente']['correo']);
    }

    public function test_charge_order_modal_ccf_exige_distrito_y_guarda_en_contribuyentes_frecuentes(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();

        $component = Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->call('seleccionarTipoDte', '03')
            ->call('abrirModalCcf')
            ->assertSet('ccfModalOpen', true)
            ->set('ccf.nit', '0614-990101-101-9')
            ->set('ccf.nrc', '987654-3')
            ->set('ccf.nombre', 'Comercial Nueva S.A. de C.V.')
            ->set('ccf.codActividad', '47110')
            ->set('ccf.descActividad', 'Comercio al por menor')
            ->set('ccf.departamento', '06')
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '')
            ->set('ccf.direccion', 'Avenida Jerusalén #10')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', true)
            ->assertSet('ccfModalError', fn ($val) => is_string($val) && str_contains($val, 'distrito'));

        $component
            ->set('ccf.distrito', '14')
            ->set('ccf.correo', 'facturas@comercialnueva.example')
            ->set('guardarContribuyenteFrecuente', true)
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('correoCliente', 'facturas@comercialnueva.example')
            ->set('metodoPago', MetodoPago::TARJETA->value)
            ->set('tarjetaAprobada', true)
            ->call('charge');

        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '06149901011019',
            'distrito' => '14',
        ]);

        $venta = VentaFiscalPos::where('pedido_id', $pedido->getKey())->firstOrFail();
        $this->assertSame('03', $venta->cola->payload_envio['tipoDte']);
        $this->assertSame('14', $venta->cola->payload_envio['cliente']['distrito']);
        $this->assertSame('facturas@comercialnueva.example', $venta->cola->payload_envio['cliente']['correo']);
    }

    public function test_charge_order_art119_bloquea_y_permite_al_completar_identificacion(): void
    {
        Queue::fake();

        $banquete = Producto::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'categoria_id' => $this->product->categoria_id,
            'nombre' => 'Banquete Art 119',
            'precio' => 25000.01,
            'disponibilidad' => 'DISPONIBLE',
        ]);

        $pedido = $this->nuevoPedido($banquete);

        $component = Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->set('montoRecibido', '25001.00')
            ->call('charge')
            ->assertSet('feedback', fn ($val) => is_string($val) && str_contains($val, '25,000.00'));

        $this->assertDatabaseCount('pagos', 0);

        $component
            ->set('identificacionNombre', 'María Elena Rivas')
            ->set('identificacionDocumento', '01234567-8')
            ->call('charge');

        $this->assertDatabaseCount('pagos', 1);
        $venta = VentaFiscalPos::where('pedido_id', $pedido->getKey())->firstOrFail();
        $this->assertSame('María Elena Rivas', $venta->cola->payload_envio['cliente']['nombre']);
    }

    public function test_order_entry_guarda_correo_opcional_y_prefilla_charge_order(): void
    {
        $pedido = $this->nuevoPedido();

        $component = Livewire::test(OrderEntry::class, ['pedido' => $pedido])
            ->assertSet('correoCliente', '')
            ->call('saveCustomer', 'Ana López', 'a@b')
            ->assertSet('correoCliente', '');

        $this->assertNull($pedido->fresh()->correo_cliente);

        $component
            ->call('saveCustomer', 'Ana López', '  Ana.Lopez@Example.COM  ')
            ->assertSet('nombreCliente', 'Ana López')
            ->assertSet('correoCliente', 'ana.lopez@example.com');

        $this->assertSame('Ana López', $pedido->fresh()->nombre_cliente);
        $this->assertSame('ana.lopez@example.com', $pedido->fresh()->correo_cliente);

        Livewire::test(ChargeOrder::class, ['pedido' => $pedido->fresh()])
            ->assertSet('correoCliente', 'ana.lopez@example.com')
            ->assertSet('identificacionNombre', 'Ana López');
    }
}
