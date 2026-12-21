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

    public function test_charge_order_modal_ccf_muestra_dropdowns_dependientes_y_rechaza_combinaciones_invalidas(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();

        $component = Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->call('seleccionarTipoDte', '03')
            ->call('abrirModalCcf')
            ->assertSee('06 — San Salvador')
            ->assertDontSee('Otro (Para extranjeros)')
            ->set('ccf.nit', '0614-990101-101-9')
            ->set('ccf.nrc', '987654-3')
            ->set('ccf.nombre', 'Comercial Nueva S.A. de C.V.')
            ->set('ccf.codActividad', '47110')
            ->set('ccf.descActividad', 'Comercio al por menor')
            ->set('ccf.direccion', 'Avenida Jerusalén #10')
            ->set('ccf.departamento', '06')
            ->assertSee('23 — San Salvador Centro')
            ->set('ccf.municipio', '23')
            ->assertSee('14 — San Salvador')
            ->set('ccf.distrito', '14');

        $this->assertCount(14, $component->instance()->departamentosCcf);
        $this->assertCount(5, $component->instance()->municipiosCcf);
        $this->assertCount(5, $component->instance()->distritosCcf);
        $this->assertNotContains('00', array_column($component->instance()->departamentosCcf, 'codigo'));

        // Municipio que no pertenece al departamento seleccionado.
        $component
            ->set('ccf.municipio', '14')
            ->set('ccf.distrito', '14')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', true)
            ->assertSet('ccfModalError', fn ($val) => is_string($val) && str_contains($val, 'municipio'));

        // Distrito que no pertenece al municipio seleccionado.
        $component
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '01')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', true)
            ->assertSet('ccfModalError', fn ($val) => is_string($val) && str_contains($val, 'distrito'));

        // El caso 00/00/00 se rechaza por alcance del producto, no por el esquema.
        $component
            ->set('ccf.departamento', '00')
            ->set('ccf.municipio', '00')
            ->set('ccf.distrito', '00')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', true)
            ->assertSet('ccfModalError', fn ($val) => is_string($val) && str_contains($val, 'receptores nacionales'));

        $this->assertDatabaseCount('contribuyentes_frecuentes', 0);

        // La combinación válida 06/23/14 sigue permitiendo guardar.
        $component
            ->set('ccf.departamento', '06')
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '14')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('ccfModalError', null);

        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '06149901011019',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
        ]);
    }

    public function test_charge_order_modal_ccf_limpia_descendientes_al_cambiar_padre_y_permite_cabanas(): void
    {
        Queue::fake();

        $pedido = $this->nuevoPedido();

        $component = Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->call('seleccionarTipoDte', '03')
            ->call('abrirModalCcf')
            ->set('ccf.departamento', '06')
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '14')
            ->assertSet('ccf.distrito', '14')
            ->set('ccf.municipio', '24')
            ->assertSet('ccf.municipio', '24')
            ->assertSet('ccf.distrito', '')
            ->set('ccf.distrito', '16')
            ->assertSet('ccf.distrito', '16')
            ->set('ccf.departamento', '09')
            ->assertSet('ccf.departamento', '09')
            ->assertSet('ccf.municipio', '')
            ->assertSet('ccf.distrito', '');

        $this->assertCount(2, $component->instance()->municipiosCcf);
        $this->assertSame([], $component->instance()->distritosCcf);

        // Cabañas: 10 = Este (Sensuntepeque 06) se guarda correctamente.
        $component
            ->set('ccf.nit', '0614-990101-101-9')
            ->set('ccf.nrc', '987654-3')
            ->set('ccf.nombre', 'Comercial Cabañas S.A. de C.V.')
            ->set('ccf.codActividad', '47110')
            ->set('ccf.descActividad', 'Comercio al por menor')
            ->set('ccf.direccion', 'Barrio El Centro')
            ->set('ccf.municipio', '10')
            ->assertSee('06 — Sensuntepeque')
            ->set('ccf.distrito', '06')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('ccfModalError', null);

        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '06149901011019',
            'departamento' => '09',
            'municipio' => '10',
            'distrito' => '06',
        ]);
    }

    public function test_charge_order_ccf_03_sanea_contribuyente_frecuente_legado_y_no_transmite_combinaciones_invalidas(): void
    {
        Queue::fake();

        $legadoMunicipio = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-111-0',
            'nrc' => '123456-7',
            'nombre' => 'Empresa Legado Municipio S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '14',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'correo' => null,
        ]);

        $pedido = $this->nuevoPedido();

        Livewire::test(ChargeOrder::class, ['pedido' => $pedido])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legadoMunicipio->getKey())
            ->assertSet('ccf.nit', '06141203181110')
            ->assertSet('ccf.nrc', '1234567')
            ->assertSet('ccf.nombre', 'Empresa Legado Municipio S.A. de C.V.')
            ->assertSet('ccf.departamento', '06')
            ->assertSet('ccf.municipio', '')
            ->assertSet('ccf.distrito', '')
            ->assertSet('ccfModalAviso', fn ($val) => is_string($val) && str_contains($val, 'municipio'))
            ->set('montoRecibido', '5.00')
            ->call('charge')
            ->assertSet('feedback', fn ($val) => is_string($val) && str_contains($val, 'geográficos'));

        $this->assertDatabaseCount('pagos', 0);
        $this->assertDatabaseCount('ventas_fiscales_pos', 0);

        $legadoDistrito = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-111-1',
            'nrc' => '123456-8',
            'nombre' => 'Empresa Legado Distrito S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '01',
            'complemento' => 'Centro de San Salvador',
            'correo' => null,
        ]);

        Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legadoDistrito->getKey())
            ->assertSet('ccf.departamento', '06')
            ->assertSet('ccf.municipio', '23')
            ->assertSet('ccf.distrito', '')
            ->assertSet('ccfModalAviso', fn ($val) => is_string($val) && str_contains($val, 'distrito'));

        $legadoDepartamento = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-111-2',
            'nrc' => '123456-9',
            'nombre' => 'Empresa Legado Departamento S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '99',
            'municipio' => '23',
            'distrito' => '14',
            'complemento' => 'Dirección antigua',
            'correo' => null,
        ]);

        Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legadoDepartamento->getKey())
            ->assertSet('ccf.departamento', '')
            ->assertSet('ccf.municipio', '')
            ->assertSet('ccf.distrito', '')
            ->assertSet('ccfModalAviso', fn ($val) => is_string($val) && str_contains($val, 'departamento'));
    }

    public function test_guardar_ccf_corrige_en_bd_el_contribuyente_frecuente_legado_y_evita_aviso_repetido(): void
    {
        Queue::fake();

        $legado = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-222-0',
            'nrc' => '123457-0',
            'nombre' => 'Empresa Legado Persistente S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '14',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'correo' => null,
        ]);

        Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legado->getKey())
            ->assertSet('ccf.departamento', '06')
            ->assertSet('ccf.municipio', '')
            ->assertSet('ccf.distrito', '')
            ->assertSet('ccfModalAviso', fn ($val) => is_string($val) && str_contains($val, 'municipio'))
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '14')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('ccfModalError', null)
            ->assertSet('ccfModalAviso', null);

        $legado->refresh();

        $this->assertSame('06', $legado->departamento);
        $this->assertSame('23', $legado->municipio);
        $this->assertSame('14', $legado->distrito);

        // Al volver a seleccionarlo ya no reaparece el aviso de códigos legados.
        Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legado->getKey())
            ->assertSet('ccf.municipio', '23')
            ->assertSet('ccf.distrito', '14')
            ->assertSet('ccfModalAviso', null);
    }

    public function test_guardar_ccf_sin_guardar_frecuente_conserva_el_registro_legado(): void
    {
        Queue::fake();

        $legado = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-223-0',
            'nrc' => '123458-0',
            'nombre' => 'Empresa Legado Sin Guardar S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '14',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'correo' => null,
        ]);

        Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legado->getKey())
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '14')
            ->set('guardarContribuyenteFrecuente', false)
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('ccfModalError', null);

        $legado->refresh();

        $this->assertSame('06', $legado->departamento);
        $this->assertSame('14', $legado->municipio);
        $this->assertSame('14', $legado->distrito);

        Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legado->getKey())
            ->assertSet('ccf.municipio', '')
            ->assertSet('ccfModalAviso', fn ($val) => is_string($val) && str_contains($val, 'municipio'));
    }

    public function test_guardar_ccf_rechaza_cambiar_el_nit_a_uno_ya_registrado_aunque_el_existente_sea_legado_con_formato(): void
    {
        Queue::fake();

        $otro = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-333-0',
            'nrc' => '123459-0',
            'nombre' => 'Empresa Existente S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
            'complemento' => 'Centro de San Salvador',
            'correo' => null,
        ]);

        $legado = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '0614-120318-222-0',
            'nrc' => '123457-0',
            'nombre' => 'Empresa Legado Duplicado S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '14',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'correo' => null,
        ]);

        $componente = Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legado->getKey())
            ->call('abrirModalCcf')
            ->set('ccf.nit', '0614-120318-333-0')
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '14')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', true)
            ->assertSet('ccfModalError', fn ($val) => is_string($val) && str_contains($val, 'Ya existe otro contribuyente frecuente'));

        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'id' => $legado->getKey(),
            'nit' => '0614-120318-222-0',
            'municipio' => '14',
            'distrito' => '14',
        ]);
        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'id' => $otro->getKey(),
            'nit' => '0614-120318-333-0',
            'municipio' => '23',
            'distrito' => '14',
        ]);

        $componente
            ->set('ccf.nit', '0614-120318-444-0')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('ccfModalError', null);

        $legado->refresh();

        $this->assertSame('06141203184440', $legado->nit);
        $this->assertSame('06', $legado->departamento);
        $this->assertSame('23', $legado->municipio);
        $this->assertSame('14', $legado->distrito);
    }

    public function test_guardar_ccf_rechaza_cambiar_el_nit_a_uno_que_choca_con_la_restriccion_unica(): void
    {
        Queue::fake();

        $otro = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '06141203183330',
            'nrc' => '123459-0',
            'nombre' => 'Empresa Existente S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '23',
            'distrito' => '14',
            'complemento' => 'Centro de San Salvador',
            'correo' => null,
        ]);

        $legado = ContribuyenteFrecuente::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nit' => '06141203182220',
            'nrc' => '123457-0',
            'nombre' => 'Empresa Legado Duplicado S.A. de C.V.',
            'cod_actividad' => '62010',
            'desc_actividad' => 'Desarrollo de software',
            'departamento' => '06',
            'municipio' => '14',
            'distrito' => '14',
            'complemento' => 'Colonia Escalón, San Salvador',
            'correo' => null,
        ]);

        $componente = Livewire::test(ChargeOrder::class, ['pedido' => $this->nuevoPedido()])
            ->call('seleccionarTipoDte', '03')
            ->call('seleccionarContribuyente', $legado->getKey())
            ->call('abrirModalCcf')
            ->set('ccf.nit', '0614-120318-333-0')
            ->set('ccf.municipio', '23')
            ->set('ccf.distrito', '14')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', true)
            ->assertSet('ccfModalError', fn ($val) => is_string($val) && str_contains($val, 'Ya existe otro contribuyente frecuente'));

        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'id' => $legado->getKey(),
            'nit' => '06141203182220',
            'municipio' => '14',
            'distrito' => '14',
        ]);
        $this->assertDatabaseHas('contribuyentes_frecuentes', [
            'id' => $otro->getKey(),
            'nit' => '06141203183330',
            'municipio' => '23',
            'distrito' => '14',
        ]);

        $componente
            ->set('ccf.nit', '0614-120318-444-0')
            ->call('guardarDatosCcf')
            ->assertSet('ccfModalOpen', false)
            ->assertSet('ccfModalError', null);

        $legado->refresh();

        $this->assertSame('06141203184440', $legado->nit);
        $this->assertSame('06', $legado->departamento);
        $this->assertSame('23', $legado->municipio);
        $this->assertSame('14', $legado->distrito);
    }
}
