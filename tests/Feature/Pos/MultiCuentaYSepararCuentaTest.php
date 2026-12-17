<?php

namespace Tests\Feature\Pos;

use App\Application\Printing\RenderKitchenComanda;
use App\Enums\AreaPreparacion;
use App\Enums\DisponibilidadProducto;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoMesa;
use App\Enums\FlujoUbicacionMesa;
use App\Enums\MetodoPago;
use App\Enums\TipoConexionImpresora;
use App\Enums\TipoImpresora;
use App\Enums\TipoPedido;
use App\Enums\TipoTrabajoImpresion;
use App\Filament\Pages\Pos\ChargeOrder;
use App\Filament\Pages\Pos\OrderEntry;
use App\Filament\Pages\Pos\TableSelection;
use App\Models\Categoria;
use App\Models\Establecimiento;
use App\Models\Impresora;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\TrabajoImpresion;
use App\Models\UbicacionMesa;
use App\Models\User;
use App\Services\CobroService;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class MultiCuentaYSepararCuentaTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Establecimiento $establishment;

    private Mesa $mesa;

    private Producto $burrito;

    private Producto $chicharron;

    private Producto $soda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->cashier = User::factory()->create([
            'nombre' => 'Yamileth',
            'usuario' => '21',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Los Boomwalos',
            'direccion' => 'Los Planes de Renderos',
        ]);
        $this->cashier->establecimientos()->attach($this->establishment);

        UbicacionMesa::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'nombre' => 'Salón',
            'flujo' => FlujoUbicacionMesa::MESAS,
            'orden' => 1,
            'activa' => true,
        ]);

        $this->mesa = Mesa::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'numero' => 'B-16',
            'zona' => 'Salón',
            'estado' => EstadoMesa::LIBRE,
            'activa' => true,
        ]);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => 20.00,
            'fecha_apertura' => now(),
        ]);

        Impresora::create([
            'nombre' => 'Cocina Virtual',
            'tipo' => TipoImpresora::COMANDA,
            'area' => AreaPreparacion::COCINA,
            'conexion' => TipoConexionImpresora::PDF,
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
        ]);

        Impresora::create([
            'nombre' => 'Recibos Virtual',
            'tipo' => TipoImpresora::TICKET,
            'conexion' => TipoConexionImpresora::PDF,
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
        ]);

        $catCocina = Categoria::create(['nombre' => 'Platos', 'area' => AreaPreparacion::COCINA]);
        $catBar = Categoria::create(['nombre' => 'Bebidas', 'area' => AreaPreparacion::BAR]);

        $this->burrito = Producto::create([
            'categoria_id' => $catCocina->getKey(),
            'nombre' => 'Burrito de Res',
            'precio' => 5.00,
            'disponibilidad' => DisponibilidadProducto::DISPONIBLE,
        ]);

        $this->chicharron = Producto::create([
            'categoria_id' => $catCocina->getKey(),
            'nombre' => 'Chicharrón 10 Onz',
            'precio' => 8.00,
            'disponibilidad' => DisponibilidadProducto::DISPONIBLE,
        ]);

        $this->soda = Producto::create([
            'categoria_id' => $catBar->getKey(),
            'nombre' => 'Soda',
            'precio' => 2.00,
            'disponibilidad' => DisponibilidadProducto::DISPONIBLE,
        ]);
    }

    public function test_formato_comanda_muestra_area_mesa_orden_mesero_cliente_y_omite_personas(): void
    {
        $this->actingAs($this->cashier);
        $service = app(PedidoService::class);

        $pedido = $service->startOrder(TipoPedido::MESA, $this->cashier, $this->mesa->getKey(), nombreCliente: 'Ramon Martinez');
        $service->addProduct($pedido, $this->burrito, $this->cashier);
        $service->addProduct($pedido, $this->burrito, $this->cashier);
        $service->addProduct($pedido, $this->chicharron, $this->cashier);

        $contenido = app(RenderKitchenComanda::class)->render($pedido->fresh(), null, AreaPreparacion::COCINA);

        $this->assertStringContainsString('COMANDA A COCINA', $contenido);
        $this->assertStringContainsString('MESA : B-16', $contenido);
        $this->assertStringContainsString('ORDEN : '.$pedido->codigo_corto, $contenido);
        $this->assertStringContainsString('MESERO : YAMILETH', $contenido);
        $this->assertStringContainsString('CLIENTE : RAMON MARTINEZ', $contenido);
        $this->assertStringNotContainsString('PERSONAS', $contenido);
        $this->assertStringContainsString('<----------------------->', $contenido);
        $this->assertStringContainsString('2   BURRITO DE RES', $contenido);
        $this->assertStringContainsString('1   CHICHARRÓN 10 ONZ', $contenido);
        $this->assertStringContainsString('<---Última Línea--->', $contenido);

        // Si el pedido no tiene nombre de cliente, omite la línea CLIENTE :
        $sinCliente = $service->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier, $this->mesa->getKey(), forzarNuevaCuenta: true);
        $service->addProduct($sinCliente, $this->burrito, $this->cashier);

        $contenidoLlevar = app(RenderKitchenComanda::class)->render($sinCliente->fresh(), null, AreaPreparacion::COCINA);
        $this->assertStringContainsString('MESA : B-16 (PARA LLEVAR)', $contenidoLlevar);
        $this->assertStringNotContainsString('CLIENTE :', $contenidoLlevar);
    }

    public function test_mesa_ocupada_permite_multiples_cuentas_y_solo_se_libera_al_cobrar_la_ultima(): void
    {
        config(['pos.propina_auto_mesa' => true]);
        $this->actingAs($this->cashier);
        $pedidoService = app(PedidoService::class);
        $cobroService = app(CobroService::class);

        $cuenta1 = $pedidoService->startOrder(TipoPedido::MESA, $this->cashier, $this->mesa->getKey(), nombreCliente: 'Ramón');
        $pedidoService->addProduct($cuenta1, $this->burrito, $this->cashier);

        // Tocar mesa ocupada en TableSelection abre modal y permite crear 2a cuenta para llevar en la misma mesa
        Livewire::test(TableSelection::class)
            ->call('selectTable', $this->mesa->getKey())
            ->assertSet('occupiedMesaId', $this->mesa->getKey())
            ->call('createAdditionalMesaOrder', TipoPedido::PARA_LLEVAR->value);

        $cuenta2 = Pedido::query()
            ->where('mesa_id', $this->mesa->getKey())
            ->where('id', '<>', $cuenta1->getKey())
            ->firstOrFail();

        $this->assertSame(TipoPedido::PARA_LLEVAR, $cuenta2->tipo_pedido);
        $this->assertFalse($cuenta2->propinaActiva());
        $this->assertTrue($cuenta1->fresh()->propinaActiva());

        $pedidoService->addProduct($cuenta2, $this->chicharron, $this->cashier);
        $pedidoService->sendPendingBatch($cuenta1->fresh(), $this->cashier);
        $pedidoService->sendPendingBatch($cuenta2->fresh(), $this->cashier);

        // Cobrar cuenta 1: la mesa DEBE seguir OCUPADA porque cuenta 2 sigue abierta
        $pedidoService->sendToCashRegister($cuenta1->fresh(), $this->cashier);
        $cobroService->chargeAndSend($cuenta1->fresh(), MetodoPago::EFECTIVO, '10.00', $this->cashier);

        $this->assertSame(EstadoMesa::OCUPADA, $this->mesa->fresh()->estado);

        // Cobrar cuenta 2 (última): la mesa ahora sí pasa a LIBRE
        $cobroService->chargeAndSend($cuenta2->fresh(), MetodoPago::EFECTIVO, '10.00', $this->cashier);

        $this->assertSame(EstadoMesa::LIBRE, $this->mesa->fresh()->estado);
    }

    public function test_separar_cuenta_en_caja_no_reenvia_a_cocina_recalcula_propina_y_encadena_cobro(): void
    {
        config(['pos.propina_auto_mesa' => true]);
        $this->actingAs($this->cashier);
        $pedidoService = app(PedidoService::class);

        $pedido = $pedidoService->startOrder(TipoPedido::MESA, $this->cashier, $this->mesa->getKey(), nombreCliente: 'Familia Ticas');
        $lineaBurrito = $pedidoService->addProduct($pedido, $this->burrito, $this->cashier);
        $pedidoService->addProduct($pedido, $this->burrito, $this->cashier); // qty 2 ($10.00)
        $lineaChicharron = $pedidoService->addProduct($pedido, $this->chicharron, $this->cashier); // qty 1 ($8.00)
        $pedidoService->sendPendingBatch($pedido->fresh(), $this->cashier);
        $pedidoService->sendToCashRegister($pedido->fresh(), $this->cashier);

        $comandasAntes = TrabajoImpresion::query()->where('tipo_trabajo', TipoTrabajoImpresion::COMANDA->value)->count();
        $this->assertSame(1, $comandasAntes);

        // Desde ChargeOrder, el cajero separa 1 burrito ($5) + 1 chicharrón ($8) = $13 + 10% propina ($1.30) = $14.30
        Livewire::test(ChargeOrder::class, ['pedido' => $pedido->fresh()])
            ->call('abrirModalSeparar')
            ->assertSet('splitModalOpen', true)
            ->call('incrementarSplit', $lineaBurrito->getKey())
            ->call('alternarLineaSplit', $lineaChicharron->getKey())
            ->set('splitClienteNombre', 'Ana')
            ->call('confirmarSeparar', false)
            ->assertSet('splitModalError', null)
            ->assertSet('splitModalOpen', false);

        $pedido = $pedido->fresh('detalles');
        $nuevaCuenta = Pedido::query()
            ->where('mesa_id', $this->mesa->getKey())
            ->where('id', '<>', $pedido->getKey())
            ->firstOrFail();

        // Cuenta original queda con 1 burrito ($5.00 + $0.50 propina = $5.50)
        $this->assertSame(5.00, $pedido->subtotal());
        $this->assertSame(0.50, $pedido->propinaMonto());
        $this->assertSame(5.50, $pedido->total());
        $this->assertSame(EstadoComercialPedido::PENDIENTE_COBRO, $pedido->estado_comercial);

        // Cuenta separada queda con 1 burrito + 1 chicharrón ($13.00 + $1.30 propina = $14.30), YA comandados
        $this->assertTrue($nuevaCuenta->esCuentaSeparada());
        $this->assertSame($pedido->getKey(), $nuevaCuenta->pedido_origen_id);
        $this->assertSame('Cuenta separada (de #'.$pedido->codigo_corto.')', $nuevaCuenta->etiquetaCuentaSeparada());
        $this->assertSame('Ana', $nuevaCuenta->nombre_cliente);
        $this->assertSame(13.00, $nuevaCuenta->subtotal());
        $this->assertSame(1.30, $nuevaCuenta->propinaMonto());
        $this->assertSame(14.30, $nuevaCuenta->total());
        $this->assertSame(EstadoComercialPedido::PENDIENTE_COBRO, $nuevaCuenta->estado_comercial);
        $this->assertTrue($nuevaCuenta->detalles->every(fn ($d): bool => $d->tanda_id !== null));

        // No se creó ninguna comanda adicional a cocina
        $this->assertSame($comandasAntes, TrabajoImpresion::query()->where('tipo_trabajo', TipoTrabajoImpresion::COMANDA->value)->count());

        // Cobrar la nueva cuenta muestra badge visual diferenciado y redirige a la cuenta pendiente restante
        Livewire::test(ChargeOrder::class, ['pedido' => $nuevaCuenta])
            ->assertSee('Cuenta separada (de #'.$pedido->codigo_corto.')')
            ->set('montoRecibido', '20.00')
            ->call('charge')
            ->assertRedirect(ChargeOrder::getUrl(['pedido' => $pedido->getKey()]));

        $this->assertSame($comandasAntes, TrabajoImpresion::query()->where('tipo_trabajo', TipoTrabajoImpresion::COMANDA->value)->count());
        $this->assertSame(EstadoMesa::OCUPADA, $this->mesa->fresh()->estado);
    }

    public function test_separar_cuenta_rechaza_mover_todo_o_dejar_vacio(): void
    {
        $this->actingAs($this->cashier);
        $pedidoService = app(PedidoService::class);

        $pedido = $pedidoService->startOrder(TipoPedido::MESA, $this->cashier, $this->mesa->getKey());
        $linea = $pedidoService->addProduct($pedido, $this->burrito, $this->cashier);
        $pedidoService->addProduct($pedido, $this->burrito, $this->cashier);

        $this->expectException(ValidationException::class);
        $pedidoService->splitOrder($pedido->fresh(), [$linea->getKey() => 2], $this->cashier);
    }

    public function test_comentarios_por_producto_y_orden_salen_en_comandas_de_cocina_pupusas_y_bar(): void
    {
        $this->actingAs($this->cashier);
        $pedidoService = app(PedidoService::class);

        Impresora::create([
            'nombre' => 'Bar Virtual',
            'tipo' => TipoImpresora::COMANDA,
            'area' => AreaPreparacion::BAR,
            'conexion' => TipoConexionImpresora::PDF,
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
        ]);

        Impresora::create([
            'nombre' => 'Pupusas Virtual',
            'tipo' => TipoImpresora::COMANDA,
            'area' => AreaPreparacion::PUPUSAS,
            'conexion' => TipoConexionImpresora::PDF,
            'establecimiento_id' => $this->establishment->getKey(),
            'activa' => true,
        ]);

        $catPupusas = Categoria::create(['nombre' => 'Pupusas', 'area' => AreaPreparacion::PUPUSAS]);
        $pupusa = Producto::create([
            'categoria_id' => $catPupusas->getKey(),
            'nombre' => 'Pupusa Revuelta',
            'precio' => 1.25,
            'disponibilidad' => DisponibilidadProducto::DISPONIBLE,
        ]);

        $pedido = $pedidoService->startOrder(TipoPedido::MESA, $this->cashier, $this->mesa->getKey(), nombreCliente: 'Melgar Chacon');
        $lineaBurrito = $pedidoService->addProduct($pedido, $this->burrito, $this->cashier);
        $lineaSoda = $pedidoService->addProduct($pedido, $this->soda, $this->cashier);
        $lineaPupusa = $pedidoService->addProduct($pedido, $pupusa, $this->cashier);

        // Guardar comentarios desde OrderEntry (por producto y general de orden)
        Livewire::test(OrderEntry::class, ['pedido' => $pedido->fresh()])
            ->call('openLineNoteModal', $lineaBurrito->getKey())
            ->assertSet('noteModalOpen', true)
            ->call('saveKitchenNote', 'SIN AGUACATE')
            ->assertSet('noteModalOpen', false)
            ->call('openLineNoteModal', $lineaSoda->getKey())
            ->call('saveKitchenNote', 'SIN HIELO')
            ->call('openLineNoteModal', $lineaPupusa->getKey())
            ->call('saveKitchenNote', 'BIEN DORADA')
            ->call('openOrderCommentModal')
            ->call('saveKitchenNote', 'SERVIR TODO JUNTO');

        // Agregar otro burrito sin nota NO debe fusionarse con el que tiene nota
        $pedidoService->addProduct($pedido->fresh(), $this->burrito, $this->cashier);
        $this->assertSame(2, $pedido->fresh()->detalles()->where('producto_id', $this->burrito->getKey())->count());

        $jobs = $pedidoService->sendPendingBatch($pedido->fresh(), $this->cashier);
        $this->assertCount(3, $jobs);

        $cocina = $jobs->firstWhere('area', AreaPreparacion::COCINA);
        $this->assertStringContainsString('1   BURRITO DE RES', $cocina->contenido);
        $this->assertStringContainsString('    SIN AGUACATE', $cocina->contenido);
        $this->assertStringContainsString('NOTA: SERVIR TODO JUNTO', $cocina->contenido);

        $bar = $jobs->firstWhere('area', AreaPreparacion::BAR);
        $this->assertStringContainsString('1   SODA', $bar->contenido);
        $this->assertStringContainsString('    SIN HIELO', $bar->contenido);
        $this->assertStringContainsString('NOTA: SERVIR TODO JUNTO', $bar->contenido);

        $pupusas = $jobs->firstWhere('area', AreaPreparacion::PUPUSAS);
        $this->assertStringContainsString('1   PUPUSA REVUELTA', $pupusas->contenido);
        $this->assertStringContainsString('    BIEN DORADA', $pupusas->contenido);
        $this->assertStringContainsString('NOTA: SERVIR TODO JUNTO', $pupusas->contenido);
    }
}
