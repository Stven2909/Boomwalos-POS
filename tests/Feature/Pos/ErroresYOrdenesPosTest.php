<?php

namespace Tests\Feature\Pos;

use App\Contracts\BrandingServiceInterface;
use App\Contracts\EstablishmentContextInterface;
use App\Enums\EstadoComercialPedido;
use App\Enums\EstadoMesa;
use App\Enums\OrigenPedido;
use App\Enums\TipoPedido;
use App\Filament\Pages\Pos\ChargeOrder;
use App\Filament\Pages\Pos\ListaPedidos;
use App\Filament\Pages\Pos\OrderEntry;
use App\Models\Establecimiento;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\SesionCaja;
use App\Models\User;
use App\Services\PedidoService;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class ErroresYOrdenesPosTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Establecimiento $establishment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        $this->cashier = User::factory()->create([
            'usuario' => '62',
            'password' => '1234',
        ]);
        $this->cashier->assignRole('cajero');

        $this->establishment = Establecimiento::create([
            'nombre' => 'Pupuseria Ordenes',
            'direccion' => 'Direccion de prueba',
        ]);
        $this->cashier->establecimientos()->attach($this->establishment->getKey());

        SesionCaja::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'usuario_apertura_id' => $this->cashier->getKey(),
            'monto_inicial' => '50.00',
            'fecha_apertura' => now(),
        ]);
    }

    private function prepararSesion(): void
    {
        $this->actingAs($this->cashier);
        app(EstablishmentContextInterface::class)->set($this->establishment->getKey());
    }

    private function conSesionDeSucursal(): static
    {
        return $this->withSession([
            'pos.establishment_id' => $this->establishment->getKey(),
        ]);
    }

    private function pedido(EstadoComercialPedido $estado = EstadoComercialPedido::ABIERTO): Pedido
    {
        $pedido = app(PedidoService::class)->startOrder(TipoPedido::PARA_LLEVAR, $this->cashier);

        if ($estado !== EstadoComercialPedido::ABIERTO) {
            $pedido->update(['estado_comercial' => $estado]);
        }

        return $pedido->fresh();
    }

    private function pedidoEnOtraSucursal(array $attributes = []): Pedido
    {
        $other = Establecimiento::create([
            'nombre' => 'Sucursal Secreta',
            'direccion' => 'Otra direccion',
        ]);

        return Pedido::create(array_merge([
            'numero_seguimiento' => 'OTRA-'.Str::upper(Str::random(10)),
            'tipo_pedido' => TipoPedido::PARA_LLEVAR,
            'establecimiento_id' => $other->getKey(),
            'usuario_id' => $this->cashier->getKey(),
            'origen_pedido' => OrigenPedido::CAJA,
            'codigo_corto' => 1,
            'fecha_codigo' => now()->toDateString(),
            'estado_comercial' => EstadoComercialPedido::ABIERTO,
            'propina_activa' => false,
            'propina_porcentaje' => 0,
            'propina_monto' => 0,
        ], $attributes));
    }

    public function test_pagina_404_amigable_se_renderiza_sin_sesion(): void
    {
        $response = $this->get('/ruta-que-no-existe-para-pos');

        $response->assertNotFound()
            ->assertSee('No encontramos esta página')
            ->assertSee('Ir al Punto de Venta')
            ->assertSee('/admin/pos/servicio')
            ->assertSee('/admin/pos/pedidos')
            ->assertSee(mb_strtoupper($this->establishment->nombre));
    }

    public function test_pagina_404_usa_respaldo_si_la_marca_falla(): void
    {
        $branding = Mockery::mock(BrandingServiceInterface::class);
        $branding->shouldReceive('displayName')->andThrow(new \RuntimeException('marca no disponible'));
        $this->app->instance(BrandingServiceInterface::class, $branding);

        $response = $this->get('/otra-ruta-inexistente');

        $response->assertNotFound()
            ->assertSee('No encontramos esta página')
            ->assertSee(mb_strtoupper((string) config('app.name')))
            ->assertDontSee('marca no disponible');
    }

    public function test_api_y_peticiones_json_reciben_404_json(): void
    {
        $this->getJson('/api/ruta-inexistente')
            ->assertNotFound()
            ->assertJsonStructure(['message'])
            ->assertDontSee('No encontramos esta página');

        $this->get('/api/otra-ruta-inexistente', ['Accept' => 'application/json'])
            ->assertNotFound()
            ->assertJsonStructure(['message']);

        $this->get('/ruta-web-inexistente', ['Accept' => 'application/json'])
            ->assertNotFound()
            ->assertJsonStructure(['message'])
            ->assertDontSee('No encontramos esta página');
    }

    public function test_orden_eliminada_redirige_a_lista_pedidos_con_aviso(): void
    {
        $this->prepararSesion();

        $pedido = $this->pedido();
        app(PedidoService::class)->discardEmptyDraft($pedido, $this->cashier);

        $response = $this->conSesionDeSucursal()
            ->get(OrderEntry::getUrl(['pedido' => $pedido->getKey()]));

        $response->assertRedirect(ListaPedidos::getUrl());
        $response->assertSessionHas('pos_feedback', function ($message): bool {
            return is_string($message) && str_contains($message, 'ya no existe');
        });
    }

    public function test_cobro_de_orden_inexistente_redirige_a_lista_pedidos_con_aviso(): void
    {
        $this->prepararSesion();

        $response = $this->conSesionDeSucursal()
            ->get(ChargeOrder::getUrl(['pedido' => 999999]));

        $response->assertRedirect(ListaPedidos::getUrl());
        $response->assertSessionHas('pos_feedback', function ($message): bool {
            return is_string($message) && str_contains($message, 'ya no existe');
        });
    }

    public function test_lista_pedidos_muestra_el_aviso_flasheado(): void
    {
        $this->prepararSesion();

        $this->withSession([
            'pos.establishment_id' => $this->establishment->getKey(),
            'pos_feedback' => 'La orden que intentabas abrir ya no existe.',
        ])->get(ListaPedidos::getUrl())
            ->assertOk()
            ->assertSee('La orden que intentabas abrir ya no existe.');
    }

    public function test_orden_inexistente_con_accept_json_devuelve_404_json(): void
    {
        $this->prepararSesion();

        $this->conSesionDeSucursal()
            ->getJson(OrderEntry::getUrl(['pedido' => 999999]))
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function test_orden_inexistente_en_peticion_livewire_no_redirige(): void
    {
        $this->prepararSesion();

        $this->conSesionDeSucursal()
            ->withHeaders(['X-Livewire' => 'true'])
            ->get(OrderEntry::getUrl(['pedido' => 999999]))
            ->assertNotFound()
            ->assertSee('No encontramos esta página');
    }

    public function test_orden_inexistente_sin_sucursal_activa_muestra_404_amigable(): void
    {
        $this->cashier->establecimientos()->detach();
        Establecimiento::create([
            'nombre' => 'Segunda Sucursal',
            'direccion' => 'Otra direccion',
        ]);
        $this->actingAs($this->cashier);

        $this->get(OrderEntry::getUrl(['pedido' => 999999]))
            ->assertNotFound()
            ->assertSee('No encontramos esta página');
    }

    public function test_orden_inexistente_sin_autenticacion_no_redirige_a_lista_pedidos(): void
    {
        $response = $this->get(OrderEntry::getUrl(['pedido' => 999999]));

        $response->assertRedirect('/admin/login');
        $this->assertNotSame(ListaPedidos::getUrl(), $response->headers->get('Location'));
    }

    public function test_orden_de_otra_sucursal_devuelve_404_sin_revelar_datos(): void
    {
        $this->prepararSesion();

        $ajeno = $this->pedidoEnOtraSucursal([
            'nombre_cliente' => 'Cliente Secreto',
        ]);

        $response = $this->conSesionDeSucursal()
            ->get(OrderEntry::getUrl(['pedido' => $ajeno->getKey()]));

        $response->assertNotFound()
            ->assertSee('No encontramos esta página')
            ->assertDontSee('Cliente Secreto')
            ->assertDontSee('Sucursal Secreta');
    }

    public function test_cobro_de_orden_de_otra_sucursal_devuelve_404(): void
    {
        $this->prepararSesion();

        $ajeno = $this->pedidoEnOtraSucursal([
            'nombre_cliente' => 'Cliente Secreto',
        ]);

        $response = $this->conSesionDeSucursal()
            ->get(ChargeOrder::getUrl(['pedido' => $ajeno->getKey()]));

        $response->assertNotFound()
            ->assertSee('No encontramos esta página')
            ->assertDontSee('Cliente Secreto');
    }

    public function test_orden_cerrada_redirige_a_lista_pedidos_con_aviso(): void
    {
        $this->prepararSesion();

        $pedido = $this->pedido(EstadoComercialPedido::CERRADO);

        $response = $this->conSesionDeSucursal()
            ->get(OrderEntry::getUrl(['pedido' => $pedido->getKey()]));

        $response->assertRedirect(ListaPedidos::getUrl());
        $response->assertSessionHas('pos_feedback', function ($message): bool {
            return is_string($message) && str_contains($message, 'cerrada');
        });
    }

    public function test_orden_cancelada_redirige_a_lista_pedidos_con_aviso(): void
    {
        $this->prepararSesion();

        $pedido = $this->pedido(EstadoComercialPedido::CANCELADO);

        $response = $this->conSesionDeSucursal()
            ->get(OrderEntry::getUrl(['pedido' => $pedido->getKey()]));

        $response->assertRedirect(ListaPedidos::getUrl());
        $response->assertSessionHas('pos_feedback', function ($message): bool {
            return is_string($message) && str_contains($message, 'cancelada');
        });
    }

    public function test_orden_cobrada_y_pendiente_siguen_abriendo_en_order_entry(): void
    {
        $this->prepararSesion();

        $cobrado = $this->pedido(EstadoComercialPedido::COBRADO);
        $this->conSesionDeSucursal()
            ->get(OrderEntry::getUrl(['pedido' => $cobrado->getKey()]))
            ->assertOk();

        $pendiente = $this->pedido(EstadoComercialPedido::PENDIENTE_COBRO);
        $this->conSesionDeSucursal()
            ->get(OrderEntry::getUrl(['pedido' => $pendiente->getKey()]))
            ->assertOk();
    }

    public function test_cobro_de_orden_no_pagable_redirige_con_aviso_segun_estado(): void
    {
        $this->prepararSesion();

        $casos = [
            [EstadoComercialPedido::COBRADO, 'cobrada'],
            [EstadoComercialPedido::CERRADO, 'cerrada'],
            [EstadoComercialPedido::CANCELADO, 'cancelada'],
        ];

        foreach ($casos as [$estado, $palabra]) {
            $pedido = $this->pedido($estado);

            $response = $this->conSesionDeSucursal()
                ->get(ChargeOrder::getUrl(['pedido' => $pedido->getKey()]));

            $response->assertRedirect(ListaPedidos::getUrl());
            $response->assertSessionHas('pos_feedback', function ($message) use ($palabra): bool {
                return is_string($message) && str_contains($message, $palabra);
            });
        }
    }

    public function test_cobro_de_mesa_abierta_conserva_el_409(): void
    {
        $this->prepararSesion();

        $mesa = Mesa::create([
            'establecimiento_id' => $this->establishment->getKey(),
            'numero' => '9',
            'zona' => 'SALON',
            'estado' => EstadoMesa::LIBRE,
        ]);

        $pedido = app(PedidoService::class)->startOrder(
            TipoPedido::MESA,
            $this->cashier,
            $mesa->getKey(),
        );

        $this->conSesionDeSucursal()
            ->get(ChargeOrder::getUrl(['pedido' => $pedido->getKey()]))
            ->assertStatus(409);
    }

    public function test_lista_pedidos_rutea_ordenes_segun_su_estado(): void
    {
        $this->prepararSesion();

        $pendiente = $this->pedido(EstadoComercialPedido::PENDIENTE_COBRO);
        Livewire::test(ListaPedidos::class)
            ->call('openOrder', $pendiente->getKey())
            ->assertRedirect(ChargeOrder::getUrl(['pedido' => $pendiente->getKey()]));

        $abierto = $this->pedido();
        Livewire::test(ListaPedidos::class)
            ->call('openOrder', $abierto->getKey())
            ->assertRedirect(OrderEntry::getUrl(['pedido' => $abierto->getKey()]));

        $cobrado = $this->pedido(EstadoComercialPedido::COBRADO);
        Livewire::test(ListaPedidos::class)
            ->call('openComanda', $cobrado->getKey())
            ->assertRedirect(OrderEntry::getUrl(['pedido' => $cobrado->getKey()]));
    }

    public function test_lista_pedidos_muestra_aviso_para_ordenes_cerradas_o_canceladas(): void
    {
        $this->prepararSesion();

        $cerrado = $this->pedido(EstadoComercialPedido::CERRADO);
        Livewire::test(ListaPedidos::class)
            ->call('openOrder', $cerrado->getKey())
            ->assertNoRedirect()
            ->assertSet('feedback', function ($feedback): bool {
                return is_string($feedback) && str_contains($feedback, 'cerrado');
            });

        $cancelado = $this->pedido(EstadoComercialPedido::CANCELADO);
        Livewire::test(ListaPedidos::class)
            ->call('openOrder', $cancelado->getKey())
            ->assertNoRedirect()
            ->assertSet('feedback', function ($feedback): bool {
                return is_string($feedback) && str_contains($feedback, 'cancelado');
            });
    }

    public function test_lista_pedidos_no_abre_ordenes_inexistentes_o_de_otra_sucursal(): void
    {
        $this->prepararSesion();

        $ajeno = $this->pedidoEnOtraSucursal();

        Livewire::test(ListaPedidos::class)
            ->call('openOrder', $ajeno->getKey())
            ->assertNoRedirect()
            ->assertSet('feedback', function ($feedback): bool {
                return is_string($feedback) && str_contains($feedback, 'ya no est');
            });

        Livewire::test(ListaPedidos::class)
            ->call('openComanda', 999999)
            ->assertNoRedirect()
            ->assertSet('feedback', function ($feedback): bool {
                return is_string($feedback) && str_contains($feedback, 'ya no est');
            });
    }
}
