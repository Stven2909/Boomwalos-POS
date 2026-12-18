<?php

namespace Tests\Feature\Pos;

use App\Contracts\EstablishmentContextInterface;
use App\Enums\EstadoComercialPedido;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use App\Filament\Pages\Pos\OrderEntry;
use App\Filament\Pages\Pos\ServiceSelection;
use App\Filament\Pages\Pos\TableSelection;
use App\Models\Categoria;
use App\Models\Establecimiento;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\SesionCaja;
use App\Models\TandaPedido;
use App\Models\User;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BorradoresAbandonadosTest extends TestCase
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
            'usuario' => '61',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Pupuseria Borradores',
            'direccion' => 'Direccion de prueba',
        ]);
        $this->cashier->establecimientos()->attach($this->establishment->getKey());
        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());
        $this->actingAs($this->cashier);

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => '50.00',
            'fecha_apertura' => now(),
        ]);

        $category = Categoria::create(['nombre' => 'Bebidas']);
        $this->product = Producto::create([
            'categoria_id' => $category->getKey(),
            'nombre' => 'Cafe negro',
            'precio' => 2,
            'disponibilidad' => 'DISPONIBLE',
        ]);
    }

    private function borrador(): Pedido
    {
        return app(PedidoService::class)->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);
    }

    private function borradorCrudo(Establecimiento $establecimiento): Pedido
    {
        return Pedido::create([
            'numero_seguimiento' => 'TEST-'.Str::upper(Str::random(10)),
            'tipo_pedido' => TipoPedido::PARA_LLEVAR,
            'establecimiento_id' => $establecimiento->getKey(),
            'usuario_id' => $this->cashier->getKey(),
            'origen_pedido' => OrigenPedido::CAJA,
            'codigo_corto' => 1,
            'fecha_codigo' => now()->toDateString(),
            'estado_comercial' => EstadoComercialPedido::ABIERTO,
            'propina_activa' => false,
            'propina_porcentaje' => 0,
            'propina_monto' => 0,
        ]);
    }

    private function envejecer(Pedido $pedido, int $horas = 25): void
    {
        DB::table('pedidos')
            ->where('id', $pedido->getKey())
            ->update(['updated_at' => now()->subHours($horas)]);
    }

    public function test_visitar_servicio_no_elimina_el_borrador_vacio(): void
    {
        $pedido = $this->borrador();

        Livewire::test(ServiceSelection::class)->assertOk();

        $this->assertDatabaseHas('pedidos', ['id' => $pedido->getKey()]);
    }

    public function test_visitar_mesas_no_elimina_el_borrador_vacio(): void
    {
        $pedido = $this->borrador();

        Livewire::test(TableSelection::class)->assertOk();

        $this->assertDatabaseHas('pedidos', ['id' => $pedido->getKey()]);
    }

    public function test_iniciar_una_cuenta_nueva_no_elimina_el_borrador_anterior(): void
    {
        $pedido = $this->borrador();

        Livewire::test(OrderEntry::class, ['pedido' => $pedido])
            ->call('startFreshOrder')
            ->assertRedirect();

        $this->assertDatabaseHas('pedidos', ['id' => $pedido->getKey()]);
        $this->assertSame(2, Pedido::query()->count());
    }

    public function test_descartar_borrador_explicito_sigue_eliminando_el_pedido(): void
    {
        $pedido = $this->borrador();

        Livewire::test(OrderEntry::class, ['pedido' => $pedido])
            ->call('discardEmptyAndBack')
            ->assertRedirect(ServiceSelection::getUrl());

        $this->assertDatabaseMissing('pedidos', ['id' => $pedido->getKey()]);
    }

    public function test_limpieza_programada_solo_elimina_borradores_vacios_y_antiguos(): void
    {
        $service = app(PedidoService::class);

        $oldEmpty = $this->borrador();
        $freshEmpty = $this->borrador();
        $oldWithActiveLine = $this->borrador();
        $service->addProduct($oldWithActiveLine, $this->product, $this->cashier);
        $oldPending = $this->borrador();
        $oldPending->update(['estado_comercial' => EstadoComercialPedido::PENDIENTE_COBRO]);
        $oldWithTanda = $this->borrador();
        TandaPedido::create([
            'pedido_id' => $oldWithTanda->getKey(),
            'numero_tanda' => 1,
        ]);

        $this->envejecer($oldEmpty);
        $this->envejecer($oldWithActiveLine);
        $this->envejecer($oldPending);
        $this->envejecer($oldWithTanda);

        $eliminados = $service->purgeStaleEmptyDrafts(24);

        $this->assertSame(1, $eliminados);
        $this->assertDatabaseMissing('pedidos', ['id' => $oldEmpty->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $freshEmpty->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $oldWithActiveLine->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $oldPending->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $oldWithTanda->getKey()]);
    }

    public function test_comando_de_limpieza_respeta_la_antiguedad_y_la_sucursal(): void
    {
        $otherEstablishment = Establecimiento::create([
            'nombre' => 'Pupuseria Otra Sucursal',
            'direccion' => 'Otra direccion',
        ]);

        $oldOwn = $this->borradorCrudo($this->establishment);
        $freshOwn = $this->borradorCrudo($this->establishment);
        $oldOther = $this->borradorCrudo($otherEstablishment);

        $this->envejecer($oldOwn, 30);
        $this->envejecer($oldOther, 30);

        $this->artisan('pos:limpiar-borradores', [
            '--establecimiento' => $this->establishment->getKey(),
        ])->assertExitCode(0);

        $this->assertDatabaseMissing('pedidos', ['id' => $oldOwn->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $freshOwn->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $oldOther->getKey()]);

        $this->artisan('pos:limpiar-borradores')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('pedidos', ['id' => $oldOther->getKey()]);
        $this->assertDatabaseHas('pedidos', ['id' => $freshOwn->getKey()]);
    }
}
